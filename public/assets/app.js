const API_BASE = '../api';
const IMG_BASE = '../assets/img';

const ASSET_BY_NAME = [
  [/durum|tacos/i, 'DURUM.png'],
  [/barquette.*kebab|box.*kebab/i, 'kebabFritte.webp'],
  [/barquette.*frit/i, 'barquetteFrite.webp'],
  [/assiette.*mixte/i, 'assietteMixte.webp'],
  [/assiette.*poulet/i, 'assiettePoulet.webp'],
  [/assiette.*kebab/i, 'assietteKebab.webp'],
  [/assiette.*kofte|kefta/i, 'assietteKofte.webp'],
  [/assiette.*saucisse/i, 'assietteSaucisseTurc.webp'],
  [/assiette.*cheese/i, 'assietteCheeseBurger.webp'],
  [/assiette.*burger/i, 'assietteBurgers.webp'],
  [/cheese ?burger/i, 'cheese burger.webp'],
  [/saucisse tur(?:c|que)/i, 'saucisseTurc.webp'],
  [/brochette/i, 'brochettedepoulet.webp'],
  [/croquette/i, 'Jalapenos.webp'],
  [/kofte|kefta/i, 'kofte.webp'],
  [/kebab/i, 'kebab.webp'],
  [/hamburger|burger/i, 'hamburger.webp'],
  [/v[ée]g[ée]tarien/i, 'végétarien.webp'],
  [/nugget/i, 'nuggets.webp'],
  [/tender/i, 'tenders.webp'],
  [/mozza/i, 'mozzaSticks.webp'],
  [/onion|oignon/i, 'onionRings.webp'],
  [/menu enfant/i, 'nuggets.webp'],
  [/frit/i, 'frite.webp'],
  [/tiramisu/i, 'tirrasmissu.webp'],
  [/red ?bull/i, 'redbull.webp'],
  [/eau/i, 'eau.webp'],
  [/caf[ée]/i, 'cafe.webp'],
  [/th[ée]/i, 'the.webp'],
  [/boisson|canette|cola/i, 'canette33cl.webp'],
];

const state = {
  restaurant: 'hk-doner',
  restaurantName: 'HK Doner',
  isOpen: false,
  mode: 'A_EMPORTER',
  tablesQr: [],
  categoryId: 'ALL',
  categories: [],
  products: [],
  cart: [],
  activeProduct: null,
  user: null,
};
let submittingOrder = false;

const eur = (cents) => (Number(cents || 0) / 100).toFixed(2).replace('.', ',') + ' €';
const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const resolveImage = (product) => {
  const image = ASSET_BY_NAME.find(([pattern]) => pattern.test(product.name || ''));
  return `${IMG_BASE}/${image ? image[1] : 'canette33cl.webp'}`;
};

async function requestJson(url, options) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || `Erreur HTTP ${response.status}`);
  return data;
}

async function loadMenu() {
  try {
    const data = await requestJson(`${API_BASE}/menu.php?restaurant=${encodeURIComponent(state.restaurant)}`);
    state.tablesQr = data.tables_qr || [];
    state.restaurantName = data.restaurant?.name || state.restaurantName;
    state.isOpen = Boolean(data.restaurant?.is_open);
    document.getElementById('footerRestaurant').textContent = state.restaurantName;
    const tableSelect = document.getElementById('tableCode');
    tableSelect.innerHTML = '<option value="">Choisir une table</option>' + state.tablesQr.map((table) => `
      <option value="${escapeHtml(table.code)}">${escapeHtml(table.label || table.code)}</option>
    `).join('');
    state.categories = (data.categories || []).map(({ id, name }) => ({ id, name }));
    state.products = (data.categories || []).flatMap((category) => (category.products || []).map((product) => ({
      ...product,
      category_id: category.id,
      category_name: category.name,
      image_url: resolveImage(product),
    })));

    document.getElementById('restaurantName').textContent = state.restaurantName;
    document.getElementById('menuStatus').textContent = state.isOpen
      ? 'Ouvert · commande en ligne'
      : 'Actuellement fermé';
    document.getElementById('menuStatus').classList.toggle('is-closed', !state.isOpen);
    renderCategories();
    renderMenu();
    renderCart();
  } catch (error) {
    showNotice(error.message, true);
    document.getElementById('menuGrid').innerHTML = '<p class="empty-state">Le menu est indisponible pour le moment.</p>';
  }
}

async function loadAuthState() {
  const { user } = await window.HKAuth.current();
  state.user = user;
  const link = document.getElementById('accountLink');
  if (user?.role === 'CUSTOMER') {
    link.href = 'account.html';
    link.textContent = 'Mon compte';
    document.getElementById('customerFirstName').value = user.first_name;
  } else if (user?.role === 'RESTAURANT') {
    link.href = 'management.html';
    link.textContent = 'Gestion';
  }
}

function renderCategories() {
  const bar = document.getElementById('catBar');
  const categories = [{ id: 'ALL', name: 'Tout' }, ...state.categories];
  bar.innerHTML = categories.map((category) => `
    <button class="chip ${String(state.categoryId) === String(category.id) ? 'active' : ''}" data-cat="${escapeHtml(category.id)}">
      ${escapeHtml(category.name)}
    </button>
  `).join('');
  bar.querySelectorAll('[data-cat]').forEach((button) => {
    button.addEventListener('click', () => {
      state.categoryId = button.dataset.cat;
      renderCategories();
      renderMenu();
    });
  });
}

function renderMenu() {
  const grid = document.getElementById('menuGrid');
  const products = state.categoryId === 'ALL'
    ? state.products
    : state.products.filter((product) => String(product.category_id) === String(state.categoryId));

  grid.innerHTML = products.length ? products.map((product) => `
    <article class="card">
      <img class="product-image" src="${product.image_url}" alt="${escapeHtml(product.name)}" loading="lazy"
        onerror="this.onerror=null;this.src='${IMG_BASE}/DURUM.png'">
      <div class="card-copy">
        <span class="badge">${escapeHtml(product.badge && product.badge !== 'NONE' ? product.badge : product.category_name)}</span>
        <h3>${escapeHtml(product.name)}</h3>
        <p class="muted">${escapeHtml(product.description)}</p>
        ${product.allergens ? `<small class="allergens">Allergènes : ${escapeHtml(product.allergens)}</small>` : ''}
      </div>
      <div class="price-row">
        <span class="price">${eur(product.price_cents)}</span>
        <button class="btn btn-gold" data-product="${Number(product.id)}">Choisir</button>
      </div>
    </article>
  `).join('') : '<p class="empty-state">Aucun produit dans cette catégorie.</p>';

  grid.querySelectorAll('[data-product]').forEach((button) => {
    button.addEventListener('click', () => openProductModal(Number(button.dataset.product)));
  });
}

function openProductModal(productId) {
  const product = state.products.find((item) => Number(item.id) === productId);
  if (!product) return;
  state.activeProduct = product;
  const modal = document.getElementById('productModal');
  document.getElementById('productModalTitle').textContent = product.name;
  document.getElementById('productModalPrice').textContent = eur(product.price_cents);
  document.getElementById('productModalGroups').innerHTML = (product.option_groups || []).map((group) => {
    const inputType = Number(group.max_select) === 1 ? 'radio' : 'checkbox';
    return `
      <fieldset class="option-group" data-group="${Number(group.id)}" data-min="${Number(group.min_select)}" data-max="${Number(group.max_select)}">
        <legend>${escapeHtml(group.name)} <span class="muted">(${group.min_select === group.max_select ? `choisir ${group.min_select}` : `jusqu’à ${group.max_select}`})</span></legend>
        ${(group.items || []).map((option) => `
          <label class="option-row">
            <span><input type="${inputType}" name="option-${Number(group.id)}" value="${Number(option.id)}" data-price="${Number(option.price_delta_cents)}"> ${escapeHtml(option.name)}</span>
            ${Number(option.price_delta_cents) ? `<span>+ ${eur(option.price_delta_cents)}</span>` : ''}
          </label>
        `).join('')}
      </fieldset>
    `;
  }).join('');
  document.getElementById('productQuantity').value = '1';
  document.getElementById('productModalError').textContent = '';
  modal.showModal();
}

function addActiveProduct() {
  const product = state.activeProduct;
  if (!product) return;
  const optionIds = [];
  for (const group of document.querySelectorAll('#productModalGroups [data-group]')) {
    const selected = [...group.querySelectorAll('input:checked')];
    if (selected.length < Number(group.dataset.min) || selected.length > Number(group.dataset.max)) {
      document.getElementById('productModalError').textContent = `Vérifiez votre choix : ${group.querySelector('legend').textContent.trim()}.`;
      return;
    }
    optionIds.push(...selected.map((input) => Number(input.value)));
  }
  const quantity = Math.min(50, Math.max(1, Number(document.getElementById('productQuantity').value) || 1));
  state.cart.push({ product_id: Number(product.id), product, quantity, option_ids: optionIds });
  document.getElementById('productModal').close();
  renderCart();
  showNotice(`${product.name} ajouté au panier.`);
}

function calculateLine(line) {
  const options = line.option_ids.map((id) => {
    for (const group of line.product.option_groups || []) {
      const option = (group.items || []).find((item) => Number(item.id) === id);
      if (option) return Number(option.price_delta_cents);
    }
    return 0;
  });
  return (Number(line.product.price_cents) + options.reduce((total, price) => total + price, 0)) * line.quantity;
}

function renderCart() {
  const list = document.getElementById('cartItems');
  list.innerHTML = state.cart.length ? state.cart.map((line, index) => {
    const selections = line.option_ids.map((id) => {
      for (const group of line.product.option_groups || []) {
        const option = (group.items || []).find((item) => Number(item.id) === id);
        if (option) return option.name;
      }
      return '';
    }).filter(Boolean);
    return `
      <li class="cart-item">
        <div><strong>${escapeHtml(line.product.name)}</strong>
          ${selections.length ? `<small>${escapeHtml(selections.join(', '))}</small>` : ''}
          <div class="quantity-control">
            <button type="button" aria-label="Retirer un article" data-quantity="${index}" data-change="-1">−</button>
            <span>${line.quantity}</span>
            <button type="button" aria-label="Ajouter un article" data-quantity="${index}" data-change="1">+</button>
          </div>
        </div>
        <span>${eur(calculateLine(line))}</span>
        <button class="remove-item" type="button" aria-label="Supprimer ${escapeHtml(line.product.name)}" data-remove="${index}">×</button>
      </li>
    `;
  }).join('') : '<li class="muted cart-empty">Votre panier est vide.</li>';
  list.querySelectorAll('[data-quantity]').forEach((button) => button.addEventListener('click', () => {
    const line = state.cart[Number(button.dataset.quantity)];
    line.quantity = Math.min(50, line.quantity + Number(button.dataset.change));
    if (line.quantity <= 0) state.cart.splice(Number(button.dataset.quantity), 1);
    renderCart();
  }));
  list.querySelectorAll('[data-remove]').forEach((button) => button.addEventListener('click', () => {
    state.cart.splice(Number(button.dataset.remove), 1);
    renderCart();
  }));

  const total = state.cart.reduce((sum, line) => sum + calculateLine(line), 0);
  document.getElementById('cartTotal').textContent = eur(total);
  document.getElementById('cartCount').textContent = String(state.cart.reduce((sum, line) => sum + line.quantity, 0));
  document.getElementById('cartCountAside').textContent = String(state.cart.reduce((sum, line) => sum + line.quantity, 0));
  document.getElementById('submitOrderBtn').disabled = state.cart.length === 0 || !state.isOpen;
}

function showNotice(message, isError = false) {
  const notice = document.getElementById('notice');
  notice.textContent = message;
  notice.classList.toggle('error', isError);
  notice.hidden = false;
  window.clearTimeout(showNotice.timeout);
  showNotice.timeout = window.setTimeout(() => { notice.hidden = true; }, 6000);
}

function updateFulfillmentFields() {
  const dineIn = state.mode === 'SUR_PLACE';
  document.getElementById('tableField').hidden = !dineIn;
  document.getElementById('tableCode').required = dineIn;
}

async function submitOrder() {
  if (!state.cart.length || submittingOrder) return;
  submittingOrder = true;
  const submitButton = document.getElementById('submitOrderBtn');
  try {
    await authReady;
    const firstName = document.getElementById('customerFirstName').value.trim();
    const tableCode = document.getElementById('tableCode').value.trim();
    if (!firstName) {
      showNotice('Veuillez indiquer votre prénom.', true);
      document.getElementById('customerFirstName').focus();
      return;
    }
    if (state.mode === 'SUR_PLACE' && !state.tablesQr.some((table) => table.code === tableCode)) {
      showNotice('Choisissez un code de table valide.', true);
      document.getElementById('tableCode').focus();
      return;
    }

    submitButton.disabled = true;
    submitButton.textContent = 'Envoi en cours…';
    try {
      const data = await requestJson(`${API_BASE}/order.php`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(state.user?.role === 'CUSTOMER' ? { 'X-CSRF-Token': window.HKAuth.csrfToken() } : {}),
        },
        body: JSON.stringify({
          restaurant: state.restaurant,
          idempotency_key: crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`,
          fulfillment_type: state.mode,
          table_code: state.mode === 'SUR_PLACE' ? tableCode : null,
          customer_first_name: firstName,
          items: state.cart.map((line) => ({
            product_id: line.product_id,
            quantity: line.quantity,
            option_item_ids: line.option_ids,
          })),
        }),
      });
      const orderNumber = data.order?.order_number;
      if (!orderNumber) throw new Error('La réponse ne contient pas de numéro de commande.');
      state.cart = [];
      renderCart();
      document.getElementById('customerFirstName').value = '';
      const success = document.getElementById('orderSuccess');
      success.innerHTML = `Commande <strong>${escapeHtml(orderNumber)}</strong> confirmée. <a href="track.html?order_number=${encodeURIComponent(orderNumber)}">Suivre ma commande</a>`;
      success.hidden = false;
      success.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } catch (error) {
      showNotice(error.message, true);
    } finally {
      submitButton.textContent = 'Confirmer la commande';
      submitButton.disabled = state.cart.length === 0 || !state.isOpen;
    }
  } finally {
    submittingOrder = false;
  }
}

document.querySelectorAll('input[name="fulfillment"]').forEach((input) => {
  input.addEventListener('change', () => {
    state.mode = input.value;
    updateFulfillmentFields();
  });
});
document.getElementById('submitOrderBtn').addEventListener('click', submitOrder);
document.getElementById('addProductBtn').addEventListener('click', addActiveProduct);
document.getElementById('closeProductModal').addEventListener('click', () => document.getElementById('productModal').close());
loadMenu();
const authReady = loadAuthState().catch((error) => showNotice(error.message, true));
