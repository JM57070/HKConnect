const form = document.getElementById('loginForm');
const errorBox = document.getElementById('loginError');
const modeButtons = [...document.querySelectorAll('[data-auth-mode]')];
const firstNameField = document.getElementById('firstNameField');
const loyaltyConsent = document.getElementById('loyaltyConsent');
const loyaltyTermsAccepted = document.getElementById('loyaltyTermsAccepted');
const submitButton = document.getElementById('loginSubmit');
const firstNameInput = document.getElementById('loginFirstName');
const passwordInput = document.getElementById('loginPassword');
const heading = document.querySelector('.auth-card h1');
let registering = new URLSearchParams(location.search).get('mode') === 'register';

function landingPage(userRole) {
  if (userRole === 'RESTAURANT') return 'management.html';
  if (userRole === 'SUPER_ADMIN') return 'admin.html';
  if (userRole === 'EMPLOYEE') return 'employee.html';
  return 'account.html';
}

function updateLoginMode() {
  modeButtons.forEach((button) => {
    const active = button.dataset.authMode === (registering ? 'register' : 'login');
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', String(active));
  });
  firstNameField.hidden = !registering;
  firstNameInput.required = registering;
  loyaltyConsent.hidden = !registering;
  loyaltyTermsAccepted.required = registering;
  passwordInput.autocomplete = registering ? 'new-password' : 'current-password';
  if (registering) passwordInput.minLength = 10;
  else passwordInput.removeAttribute('minlength');
  if (!registering) loyaltyTermsAccepted.checked = false;
  heading.textContent = registering ? 'Inscription' : 'Connexion';
  document.title = `${registering ? 'Inscription' : 'Connexion'} — HKconnect`;
  submitButton.textContent = registering ? 'Inscription' : 'Connexion';
  errorBox.textContent = '';
}

modeButtons.forEach((button) => button.addEventListener('click', () => {
  registering = button.dataset.authMode === 'register';
  updateLoginMode();
}));

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  errorBox.textContent = '';
  submitButton.disabled = true;
  try {
    const payload = {
      action: registering ? 'register' : 'login',
      email: document.getElementById('loginEmail').value.trim(),
      password: document.getElementById('loginPassword').value,
    };
    if (registering) {
      payload.role = 'CUSTOMER';
      payload.first_name = firstNameInput.value.trim();
    }
    if (registering) payload.loyalty_terms_accepted = loyaltyTermsAccepted.checked;
    const data = await window.HKAuth.post(payload);
    if (!data.user?.role) throw new Error('La connexion n’a pas abouti.');
    location.href = landingPage(data.user.role);
  } catch (error) {
    errorBox.textContent = error.message;
  } finally {
    submitButton.disabled = false;
  }
});

window.HKAuth.current().then(({ user }) => {
  if (user) location.href = landingPage(user.role);
}).catch((error) => { errorBox.textContent = error.message; });
updateLoginMode();
