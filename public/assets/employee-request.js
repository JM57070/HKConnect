const employeeRequestForm = document.getElementById('employeeRequestForm');
const employeeRequestError = document.getElementById('employeeRequestError');
const employeeRequestSuccess = document.getElementById('employeeRequestSuccess');
const employeeRequestSubmit = document.getElementById('employeeRequestSubmit');
const employeeRequestBack = document.getElementById('employeeRequestBack');

window.HKAuth.current().then(({ user }) => {
  if (!user || !['RESTAURANT', 'EMPLOYEE'].includes(user.role)) {
    location.replace('login.html');
    return;
  }
  employeeRequestBack.href = user.role === 'EMPLOYEE' ? 'employee.html' : 'management.html';
}).catch((error) => {
  employeeRequestError.textContent = error.message;
  employeeRequestSubmit.disabled = true;
});

employeeRequestForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  employeeRequestError.textContent = '';
  employeeRequestSubmit.disabled = true;
  try {
    await window.HKAuth.post({
      action: 'request-employee',
      first_name: document.getElementById('employeeFirstName').value.trim(),
      email: document.getElementById('employeeEmail').value.trim(),
      employee_type: document.getElementById('employeeType').value,
      password: document.getElementById('employeePassword').value,
    });
    employeeRequestForm.hidden = true;
    employeeRequestSuccess.textContent = 'Votre demande a été envoyée. Vous pourrez vous connecter après son approbation par l’administration.';
    employeeRequestSuccess.hidden = false;
  } catch (error) {
    employeeRequestError.textContent = error.message;
    employeeRequestSubmit.disabled = false;
  }
});
