(async () => {
  if (!Auth.guard('accounts')) return;

  const form = document.getElementById('newAccountForm');
  const btn = document.getElementById('saveBtn');

  // 選「管理者」時自動勾選全部權限（之後仍可手動調整）
  form.elements.role.addEventListener('change', e => {
    if (e.target.value === 'admin') {
      form.querySelectorAll('[name=permissions]').forEach(c => { c.checked = true; });
    }
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const fd = new FormData(form);
    if (fd.get('password') !== fd.get('confirmPassword')) {
      UI.toast('兩次輸入的密碼不一致', 'error');
      return;
    }
    btn.disabled = true;
    try {
      await Api.saveAccount({
        id: null,
        username: (fd.get('username') || '').trim(),
        name: fd.get('name'),
        password: fd.get('password'),
        role: fd.get('role'),
        permissions: fd.getAll('permissions'),
        active: form.elements.active.checked
      });
      UI.toast('帳號已新增', 'success');
      setTimeout(() => { location.href = 'accounts.html'; }, 800);
    } catch (ex) {
      UI.toast(ex.message, 'error');
      btn.disabled = false;
    }
  });
})();
