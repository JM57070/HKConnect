const employeeError = document.getElementById('employeeError');

window.HKAuth.current().then(({ user }) => {
  if (!user || user.role !== 'EMPLOYEE') {
    location.replace('login.html?role=employee');
    return;
  }
  document.getElementById('employeeName').textContent = user.first_name;
}).catch((error) => {
  employeeError.textContent = error.message;
});

document.getElementById('employeeLogout').addEventListener('click', async () => {
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.replace('login.html');
  } catch (error) {
    employeeError.textContent = error.message;
  }
});
