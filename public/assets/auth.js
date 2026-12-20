(() => {
  const apiUrl = '../api/auth.php';
  let csrfToken = '';

  async function readJson(response) {
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const error = new Error(data.error || `Erreur HTTP ${response.status}`);
      error.status = response.status;
      throw error;
    }
    return data;
  }

  async function current() {
    const data = await readJson(await fetch(`${apiUrl}?action=me`, { credentials: 'same-origin' }));
    csrfToken = data.csrf_token || '';
    return data;
  }

  async function post(payload) {
    if (!csrfToken) await current();
    const data = await readJson(await fetch(`${apiUrl}?action=${encodeURIComponent(payload.action)}`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify(payload),
    }));
    csrfToken = data.csrf_token || csrfToken;
    return data;
  }

  window.HKAuth = { current, post, csrfToken: () => csrfToken };
})();
