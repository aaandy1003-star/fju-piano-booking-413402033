// 期末接後端：USE_MOCK = false，所有資料改由 php/ 底下的 API 存取資料庫
const CONFIG = {
  USE_MOCK: false,
  API_BASE: 'php/',          // 例如 php/login.php、php/get_week.php
  STORAGE_PREFIX: 'rr_',
  MOCK_DELAY: 250            // 只有 USE_MOCK = true 時才會用到
};

