const adminError = document.getElementById('adminError');
const employeeRequests = document.getElementById('employeeRequests');
const productRequests = document.getElementById('productRequests');
const employeeCreateForm = document.getElementById('employeeCreateForm');
const employeeCreateRole = document.getElementById('employeeCreateRole');
const employeeCreateType = document.getElementById('employeeCreateType');
const employeeCreateTypeLabel = document.getElementById('employeeCreateTypeLabel');
const escapeAdminHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const formatAdminPrice = (cents) => (Number(cents || 0) / 100).toFixed(2).replace('.', ',') + ' €';

async function adminRequest(url, options) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(data.error || `Erreur HTTP ${response.status}`);
    error.status = response.status;
    throw error;
  }
  return data;
}

async function adminPost(payload) {
  return adminRequest('../api/admin.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.HKAuth.csrfToken() },
    body: JSON.stringify(payload),
  });
}

function showAdminError(message) {
  adminError.textContent = message;
  adminError.hidden = false;
}

function updateEmployeeTypeField() {
  const isEmployee = employeeCreateRole.value === 'EMPLOYEE';
  employeeCreateType.hidden = !isEmployee;
  employeeCreateType.required = isEmployee;
  employeeCreateTypeLabel.hidden = !isEmployee;
}

function renderEmployeeRequest(request) {
  const typeNames = { MANAGER: 'Responsable restaurant', SERVER: 'Serveur / serveuse', DELIVERY: 'Livreur / livreuse' };
  return `
    <article class="admin-request">
      <div>
        <strong>${escapeAdminHtml(request.first_name)}</strong>
        <span>${escapeAdminHtml(request.email)} · ${typeNames[request.employee_type] || 'Équipe'}</span>
        <small>Demandée par ${escapeAdminHtml(request.requested_by)} · ${escapeAdminHtml(request.created_at)}</small>
      </div>
      <div class="admin-actions">
        <button class="btn btn-gold btn-small" type="button" data-request-action="approve-employee" data-request-id="${request.id}">Approuver</button>
        <button class="btn btn-outline btn-small" type="button" data-request-action="reject-employee" data-request-id="${request.id}">Refuser</button>
      </div>
    </article>
  `;
}

function renderProductRequest(request) {
  const details = request.details;
  const description = request.request_type === 'CREATE_PRODUCT'
    ? `Ajouter « ${escapeAdminHtml(details.name)} » dans ${escapeAdminHtml(details.category_name)} à ${formatAdminPrice(details.price_cents)}`
    : `Modifier « ${escapeAdminHtml(details.product_name)} » : ${formatAdminPrice(details.price_cents)} · ${details.is_available ? 'disponible' : 'indisponible'}`;
  return `
    <article class="admin-request">
      <div>
        <strong>${request.request_type === 'CREATE_PRODUCT' ? 'Ajout de produit' : 'Modification de produit'}</strong>
        <span>${description}</span>
        <small>Proposé par ${escapeAdminHtml(request.requested_by)} · ${escapeAdminHtml(request.created_at)}</small>
      </div>
      <div class="admin-actions">
        <button class="btn btn-gold btn-small" type="button" data-request-action="approve-product" data-request-id="${request.id}">Approuver</button>
        <button class="btn btn-outline btn-small" type="button" data-request-action="reject-product" data-request-id="${request.id}">Refuser</button>
      </div>
    </article>
  `;
}

async function loadAdmin() {
  try {
    const session = await window.HKAuth.current();
    if (!session.user || session.user.role !== 'SUPER_ADMIN') {
      location.replace('login.html?role=admin');
      return;
    }

    const data = await adminRequest('../api/admin.php');
    const restaurantSelect = document.getElementById('employeeCreateRestaurant');
    restaurantSelect.innerHTML = data.restaurants.map((restaurant) => `
      <option value="${restaurant.id}">${escapeAdminHtml(restaurant.name)}</option>
    `).join('');
    document.getElementById('employeeCreateSubmit').disabled = data.restaurants.length === 0;
    document.getElementById('employeeRequestCount').textContent = `${data.employee_requests.length} en attente`;
    document.getElementById('productRequestCount').textContent = `${data.product_change_requests.length} en attente`;
    employeeRequests.innerHTML = data.employee_requests.length
      ? data.employee_requests.map(renderEmployeeRequest).join('')
      : '<p class="empty-state">Aucune demande de compte en attente.</p>';
    productRequests.innerHTML = data.product_change_requests.length
      ? data.product_change_requests.map(renderProductRequest).join('')
      : '<p class="empty-state">Aucun changement de produit en attente.</p>';
  } catch (error) {
    if (error.status === 401 || error.status === 403) {
      location.replace('login.html?role=admin');
      return;
    }
    showAdminError(error.message);
  }
}

document.querySelector('.admin-main').addEventListener('click', async (event) => {
  const button = event.target.closest('[data-request-action]');
  if (!button) return;
  button.disabled = true;
  adminError.hidden = true;
  const actionMap = {
    'approve-employee': 'approve-employee',
    'reject-employee': 'reject-employee',
    'approve-product': 'approve-product-change',
    'reject-product': 'reject-product-change',
  };
  try {
    await adminPost({
      action: actionMap[button.dataset.requestAction],
      request_id: Number(button.dataset.requestId),
    });
    await loadAdmin();
  } catch (error) {
    showAdminError(error.message);
    button.disabled = false;
  }
});

employeeCreateForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const button = document.getElementById('employeeCreateSubmit');
  const status = document.getElementById('employeeCreateStatus');
  button.disabled = true;
  status.hidden = true;
  adminError.hidden = true;

  try {
    await adminPost({
      action: 'create-account',
      first_name: form.elements.first_name.value.trim(),
      email: form.elements.email.value.trim(),
      role: form.elements.role.value,
      employee_type: form.elements.employee_type.value,
      restaurant_id: Number(form.elements.restaurant_id.value),
      password: form.elements.password.value,
    });
    form.reset();
    updateEmployeeTypeField();
    status.textContent = 'Compte créé et activé. Transmettez les identifiants au titulaire par un canal sûr.';
    status.hidden = false;
  } catch (error) {
    showAdminError(error.message);
  } finally {
    button.disabled = false;
  }
});

employeeCreateRole.addEventListener('change', updateEmployeeTypeField);
updateEmployeeTypeField();

document.getElementById('adminLogout').addEventListener('click', async () => {
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.replace('login.html?role=admin');
  } catch (error) {
    showAdminError(error.message);
  }
});

loadAdmin();
