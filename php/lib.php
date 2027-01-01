<?php
date_default_timezone_set('Asia/Taipei');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
require __DIR__ . '/config.php';

const ALL_PERMS = ['booking', 'slots', 'accounts', 'announcements'];

/* ---------- 基礎工具 ---------- */
function out($data = true) { echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE); exit; }
function fail($msg) { echo json_encode(['ok' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE); exit; }
function input() { $j = json_decode(file_get_contents('php://input'), true); return is_array($j) ? $j : []; }

function db() {
  static $pdo;
  if (!$pdo) {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
  }
  return $pdo;
}
function q($sql, $params = []) { $st = db()->prepare($sql); $st->execute($params); return $st; }
function is_past($date, $end) { return strtotime("$date $end") <= time(); }

/* ---------- 格式轉換（欄位名稱對齊前端原本的假資料格式，ID 一律轉成數字） ---------- */
function fmt_account($a) {
  return [
    'id' => (int)$a['id'], 'username' => $a['username'], 'name' => $a['name'], 'role' => $a['role'],
    'permissions' => $a['permissions'] === '' ? [] : explode(',', $a['permissions']),
    'active' => (bool)$a['active'], 'email' => $a['email'], 'phone' => $a['phone'],
  ];
}
function fmt_room($r) {
  return ['id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['type'], 'floor' => $r['floor'],
          'capacity' => (int)$r['capacity'], 'equipment' => $r['equipment']];
}
function fmt_slot($s) {
  return ['id' => (int)$s['id'], 'start' => substr($s['start_time'], 0, 5), 'end' => substr($s['end_time'], 0, 5),
          'days' => array_map('intval', explode(',', $s['days']))];
}
function fmt_booking($b) {
  return ['id' => (int)$b['id'], 'roomId' => (int)$b['room_id'], 'date' => $b['booking_date'], 'slotId' => (int)$b['slot_id'],
          'userId' => (int)$b['user_id'], 'purpose' => $b['purpose'], 'people' => (int)$b['people'], 'note' => $b['note']];
}
function all_slots() {
  return array_map('fmt_slot', q('SELECT * FROM slots ORDER BY start_time')->fetchAll());
}

/* ---------- 登入者與權限（每次都重新查資料庫，權限異動立即生效） ---------- */
function me() {
  if (empty($_SESSION['uid'])) return null;
  $a = q('SELECT * FROM accounts WHERE id=? AND active=1', [$_SESSION['uid']])->fetch();
  return $a ? fmt_account($a) : null;
}
function need_login() { $u = me(); if (!$u) fail('請先登入'); return $u; }
function need($perm) {
  $u = need_login();
  if (!in_array($perm, $u['permissions'], true)) fail('您沒有此功能的權限');
  return $u;
}

/* ====================== 登入 ====================== */
function h_login($d) {
  $a = q('SELECT * FROM accounts WHERE username=?', [trim($d['username'] ?? '')])->fetch();
  if (!$a || !$a['active'] || !password_verify((string)($d['password'] ?? ''), $a['password'])) fail('登入失敗');
  session_regenerate_id(true);
  $_SESSION['uid'] = (int)$a['id'];
  out(fmt_account($a));
}
function h_logout($d) { $_SESSION = []; session_destroy(); out(true); }

/* ====================== 琴房、時段、今日狀態（公開） ====================== */
function h_get_rooms($d) { out(array_map('fmt_room', q('SELECT * FROM rooms ORDER BY id')->fetchAll())); }
function h_get_slots($d) { out(all_slots()); }

function h_get_status($d) {
  $today = date('Y-m-d');
  $wd = (int)date('N');
  $slots = array_values(array_filter(all_slots(), fn($s) => in_array($wd, $s['days'], true)));
  $booked = q('SELECT room_id, slot_id FROM bookings WHERE booking_date=?', [$today])->fetchAll();
  $res = [];
  foreach (q('SELECT * FROM rooms ORDER BY id')->fetchAll() as $r) {
    $free = 0;
    foreach ($slots as $s) {
      if (is_past($today, $s['end'])) continue;
      $taken = false;
      foreach ($booked as $b) {
        if ((int)$b['room_id'] === (int)$r['id'] && (int)$b['slot_id'] === $s['id']) { $taken = true; break; }
      }
      if (!$taken) $free++;
    }
    $room = fmt_room($r);
    $res[] = ['roomId' => $room['id'], 'name' => $room['name'], 'type' => $room['type'], 'floor' => $room['floor'],
              'capacity' => $room['capacity'], 'equipment' => $room['equipment'], 'total' => count($slots), 'free' => $free];
  }
  out($res);
}

/* ====================== 公告 ====================== */
function h_get_announcements($d) {
  $rows = q('SELECT * FROM announcements ORDER BY ann_date DESC, id DESC')->fetchAll();
  out(array_map(fn($n) => ['id' => (int)$n['id'], 'title' => $n['title'], 'content' => $n['content'], 'date' => $n['ann_date']], $rows));
}
function h_save_announcement($d) {
  need('announcements');
  $title = trim($d['title'] ?? '');
  $date = $d['date'] ?? '';
  if ($title === '') fail('請填寫公告標題');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('請選擇公告日期');
  $content = trim($d['content'] ?? '');
  $id = (int)($d['id'] ?? 0);
  if ($id) {
    if (!q('SELECT id FROM announcements WHERE id=?', [$id])->fetch()) fail('找不到這則公告');
    q('UPDATE announcements SET title=?, content=?, ann_date=? WHERE id=?', [$title, $content, $date, $id]);
  } else {
    q('INSERT INTO announcements (title, content, ann_date) VALUES (?,?,?)', [$title, $content, $date]);
  }
  out(true);
}
function h_delete_announcement($d) {
  need('announcements');
  q('DELETE FROM announcements WHERE id=?', [(int)($d['id'] ?? 0)]);
  out(true);
}

/* ====================== 預約 ====================== */
function h_get_week($d) {
  $start = $d['weekStart'] ?? '';
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) fail('日期格式錯誤');
  $end = date('Y-m-d', strtotime("$start +6 days"));
  $rows = q('SELECT b.*, a.name AS user_name FROM bookings b JOIN accounts a ON a.id=b.user_id
             WHERE b.room_id=? AND b.booking_date BETWEEN ? AND ?', [(int)($d['roomId'] ?? 0), $start, $end])->fetchAll();
  out(array_map(fn($r) => fmt_booking($r) + ['userName' => $r['user_name']], $rows));
}

function h_list_bookings($d) {
  $u = need('booking');
  $incl = !empty($d['includePast']);
  $sql = 'SELECT b.*, r.name AS room_name, a.name AS user_name, s.start_time, s.end_time
          FROM bookings b JOIN rooms r ON r.id=b.room_id JOIN accounts a ON a.id=b.user_id JOIN slots s ON s.id=b.slot_id';
  $params = [];
  if ($u['role'] !== 'admin') { $sql .= ' WHERE b.user_id=?'; $params[] = $u['id']; }
  $sql .= ' ORDER BY b.booking_date, s.start_time';
  $res = [];
  foreach (q($sql, $params)->fetchAll() as $r) {
    $end = substr($r['end_time'], 0, 5);
    if (!$incl && is_past($r['booking_date'], $end)) continue;
    $res[] = fmt_booking($r) + ['roomName' => $r['room_name'], 'userName' => $r['user_name'],
                                'start' => substr($r['start_time'], 0, 5), 'end' => $end];
  }
  out($res);
}

// 新增與編輯共用的驗證；$ignoreId 讓編輯時不會跟自己衝突
function check_booking($d, $ignoreId = 0) {
  $roomId = (int)($d['roomId'] ?? 0);
  $slotId = (int)($d['slotId'] ?? 0);
  $people = (int)($d['people'] ?? 0);
  $date = $d['date'] ?? '';
  $room = q('SELECT * FROM rooms WHERE id=?', [$roomId])->fetch();
  $slotRow = q('SELECT * FROM slots WHERE id=?', [$slotId])->fetch();
  if (!$room) fail('請選擇琴房');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) fail('請選擇日期');
  if (!$slotRow) fail('請選擇時段');
  $slot = fmt_slot($slotRow);
  if (!in_array((int)date('N', strtotime($date)), $slot['days'], true)) fail('該時段在這天不開放預約');
  if (is_past($date, $slot['end'])) fail('不能預約已過去的時段');
  $purpose = trim($d['purpose'] ?? '');
  if ($purpose === '') fail('請填寫使用用途');
  if ($people < 1) fail('使用人數至少為 1 人');
  if ($people > (int)$room['capacity']) fail('此琴房最多容納 ' . $room['capacity'] . ' 人');
  if (q('SELECT id FROM bookings WHERE room_id=? AND booking_date=? AND slot_id=? AND id<>?',
        [$roomId, $date, $slotId, $ignoreId])->fetch()) fail('這個時段已經被預約了，請選擇其他時段');
  return [$roomId, $date, $slotId, $purpose, $people, trim($d['note'] ?? '')];
}

function h_create_booking($d) {
  $u = need('booking');
  [$roomId, $date, $slotId, $purpose, $people, $note] = check_booking($d);
  q('INSERT INTO bookings (room_id, booking_date, slot_id, user_id, purpose, people, note) VALUES (?,?,?,?,?,?,?)',
    [$roomId, $date, $slotId, $u['id'], $purpose, $people, $note]);
  out(fmt_booking(q('SELECT * FROM bookings WHERE id=?', [db()->lastInsertId()])->fetch()));
}

function h_update_booking($d) {
  $u = need('booking');
  $id = (int)($d['id'] ?? 0);
  $b = q('SELECT * FROM bookings WHERE id=?', [$id])->fetch();
  if (!$b) fail('找不到這筆預約');
  if ($u['role'] !== 'admin' && (int)$b['user_id'] !== $u['id']) fail('只能編輯自己的預約');
  [$roomId, $date, $slotId, $purpose, $people, $note] = check_booking($d, $id);
  q('UPDATE bookings SET room_id=?, booking_date=?, slot_id=?, purpose=?, people=?, note=? WHERE id=?',
    [$roomId, $date, $slotId, $purpose, $people, $note, $id]);   // 預約者 user_id 不變
  out(fmt_booking(q('SELECT * FROM bookings WHERE id=?', [$id])->fetch()));
}

function h_delete_booking($d) {
  $u = need('booking');
  $id = (int)($d['id'] ?? 0);
  $b = q('SELECT * FROM bookings WHERE id=?', [$id])->fetch();
  if (!$b) fail('找不到這筆預約');
  if ($u['role'] !== 'admin' && (int)$b['user_id'] !== $u['id']) fail('只能刪除自己的預約');
  q('DELETE FROM bookings WHERE id=?', [$id]);
  out(true);
}

/* ====================== 時段管理 ====================== */
function h_save_slot($d) {
  need('slots');
  $start = $d['start'] ?? '';
  $end = $d['end'] ?? '';
  $re = '/^([01]\d|2[0-3]):[0-5]\d$/';
  if (!preg_match($re, $start) || !preg_match($re, $end)) fail('請輸入正確的開始與結束時間');
  if ($end <= $start) fail('結束時間必須晚於開始時間');
  $days = array_values(array_unique(array_filter(array_map('intval', (array)($d['days'] ?? [])), fn($x) => $x >= 1 && $x <= 7)));
  sort($days);
  if (!$days) fail('請至少選擇一個開放的星期');
  $id = (int)($d['id'] ?? 0);
  foreach (all_slots() as $o) {
    if ($o['id'] !== $id && array_intersect($o['days'], $days) && $start < $o['end'] && $o['start'] < $end) {
      fail("與既有時段 {$o['start']}–{$o['end']} 重疊");
    }
  }
  if ($id) {
    if (!q('SELECT id FROM slots WHERE id=?', [$id])->fetch()) fail('找不到這個時段');
    q('UPDATE slots SET start_time=?, end_time=?, days=? WHERE id=?', [$start, $end, implode(',', $days), $id]);
  } else {
    q('INSERT INTO slots (start_time, end_time, days) VALUES (?,?,?)', [$start, $end, implode(',', $days)]);
  }
  out(true);
}
function h_delete_slot($d) {   // 資料表設有 ON DELETE CASCADE，該時段的預約會一併刪除
  need('slots');
  q('DELETE FROM slots WHERE id=?', [(int)($d['id'] ?? 0)]);
  out(true);
}

/* ====================== 帳號管理 ====================== */
function h_list_accounts($d) {
  need('accounts');
  out(array_map('fmt_account', q('SELECT * FROM accounts ORDER BY id')->fetchAll()));
}

function h_save_account($d) {
  $me = need('accounts');
  $name = trim($d['name'] ?? '');
  if ($name === '') fail('請填寫姓名');
  $role = ($d['role'] ?? '') === 'admin' ? 'admin' : 'teacher';
  $perms = implode(',', array_values(array_intersect(ALL_PERMS, (array)($d['permissions'] ?? []))));
  $active = !empty($d['active']) ? 1 : 0;
  $pw = (string)($d['password'] ?? '');
  $id = (int)($d['id'] ?? 0);

  if ($id) {
    $row = q('SELECT * FROM accounts WHERE id=?', [$id])->fetch();
    if (!$row) fail('找不到這個帳號');
    if ($pw !== '' && strlen($pw) < 6) fail('密碼至少 6 個字元');
    if ($id === $me['id'] && strpos(",$perms,", ',accounts,') === false) fail('不能移除自己的帳號管理權限');
    if ($id === $me['id'] && !$active) fail('不能停用自己的帳號');
    $hash = $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : $row['password'];
    q('UPDATE accounts SET name=?, role=?, permissions=?, active=?, password=? WHERE id=?',
      [$name, $role, $perms, $active, $hash, $id]);
  } else {
    $user = trim($d['username'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $user)) fail('帳號需為 3–20 碼英數字或底線');
    if (q('SELECT id FROM accounts WHERE username=?', [$user])->fetch()) fail('這個帳號已被使用');
    if (strlen($pw) < 6) fail('密碼至少 6 個字元');
    q('INSERT INTO accounts (username, password, name, role, permissions, active) VALUES (?,?,?,?,?,?)',
      [$user, password_hash($pw, PASSWORD_DEFAULT), $name, $role, $perms, $active]);
  }
  out(true);
}

function h_delete_account($d) {
  $me = need('accounts');
  $id = (int)($d['id'] ?? 0);
  if ($id === $me['id']) fail('不能刪除自己目前登入的帳號');
  q('DELETE FROM accounts WHERE id=?', [$id]);   // 該帳號的預約由 CASCADE 一併刪除
  out(true);
}

/* ====================== 個人資料（只能操作自己，id 取自 session） ====================== */
function h_get_profile($d) { out(need_login()); }

function h_update_profile($d) {
  $me = need_login();
  $row = q('SELECT * FROM accounts WHERE id=?', [$me['id']])->fetch();
  $name = trim($d['name'] ?? '');
  $email = trim($d['email'] ?? '');
  $phone = trim($d['phone'] ?? '');
  if ($name === '') fail('請填寫姓名');
  if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('電子信箱格式不正確');
  if ($phone !== '' && !preg_match('/^[0-9+\-#() ]{6,20}$/', $phone)) fail('聯絡電話格式不正確');
  $hash = $row['password'];
  if (!empty($d['newPassword'])) {
    if (!password_verify((string)($d['oldPassword'] ?? ''), $row['password'])) fail('舊密碼不正確');
    if (strlen($d['newPassword']) < 6) fail('新密碼至少 6 個字元');
    $hash = password_hash($d['newPassword'], PASSWORD_DEFAULT);
  }
  q('UPDATE accounts SET name=?, email=?, phone=?, password=? WHERE id=?', [$name, $email, $phone, $hash, $me['id']]);
  out(fmt_account(q('SELECT * FROM accounts WHERE id=?', [$me['id']])->fetch()));
}

/* ====================== 分派：依檔名呼叫對應函式 ====================== */
if (!defined('NO_DISPATCH')) {
  $action = basename($_SERVER['SCRIPT_NAME'], '.php');
  $fn = 'h_' . $action;
  if (!preg_match('/^[a-z_]+$/', $action) || !function_exists($fn)) fail('未知的 API');
  try {
    $fn(input());
  } catch (PDOException $e) {
    error_log($e->getMessage());
    fail('資料庫發生錯誤，請稍後再試');
  }
}
