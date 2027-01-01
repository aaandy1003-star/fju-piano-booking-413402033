const Auth = {
  KEY: 'rr_session',

  current() {
    try { return JSON.parse(sessionStorage.getItem(this.KEY)); } catch { return null; }
  },
  async login(username, password) {
    const user = await Api.login(username, password);   // 真實模式：伺服器同時建立 session
    sessionStorage.setItem(this.KEY, JSON.stringify(user));
    return user;
  },
  async logout() {
    // 先通知伺服器清除 session；即使失敗（例如已逾時），前端仍照常登出
    try { await Api.logout(); } catch (e) { /* 忽略 */ }
    sessionStorage.removeItem(this.KEY);
    UI.flash('您已成功登出', 'success');
    location.href = 'index.html';
  },
  can(perm) {
    const u = this.current();
    return !!u && u.active !== false && (u.permissions || []).includes(perm);
  },
  // 頁面守衛：沒登入導向登入頁，沒權限導回首頁
  guard(perm) {
    const u = this.current();
    if (!u) {
      UI.flash('請先登入後再使用此功能', 'info');
      location.replace('login.html?next=' + encodeURIComponent(location.pathname.split('/').pop() || 'index.html'));
      return false;
    }
    if (perm && !this.can(perm)) {
      UI.flash('您沒有使用此功能的權限', 'error');
      location.replace('index.html');
      return false;
    }
    return true;
  }
};


