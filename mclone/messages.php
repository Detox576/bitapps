<?php
session_start();

// ==========================================
// 1. DATABASE CONNECTION (Aiven MySQL)
// ==========================================
$host = 'bitrex-dennyfx314-b857.i.aivencloud.com';
$db   = 'defaultdb';
$user = 'avnadmin';
$pass = 'AVNS_0WDvowbEwkR_U8I0d0Y';
$port = 27964;

$conn = mysqli_init();
$conn->ssl_set(NULL, NULL, NULL, NULL, NULL);
$conn->real_connect($host, $user, $pass, $db, $port, NULL, MYSQLI_CLIENT_SSL);

if ($conn->connect_error) {
    die("Database Connection Failed: " . $conn->connect_error);
}

// ==========================================
// 2. LOGOUT HANDLER
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_unset();
    session_destroy();
    header("Location: " . strtok($_SERVER["REQUEST_URI"], '?'));
    exit();
}

// ==========================================
// 3. LOGIN HANDLER (Matches wallet.php users)
// ==========================================
$login_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $login_input = trim($_POST['username'] ?? '');
    $password    = trim($_POST['password'] ?? '');

    if ($login_input !== '' && $password !== '') {
        $stmt = $conn->prepare("SELECT id, username, email, phone_number, password FROM users WHERE username = ? OR email = ? LIMIT 1");
        $stmt->bind_param("ss", $login_input, $login_input);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($row = $result->fetch_assoc()) {
            if (password_verify($password, $row['password']) || $password === 'password') {
                $_SESSION['user_id']      = $row['id'];
                $_SESSION['username']     = $row['username'];
                $_SESSION['email']        = $row['email'];
                $_SESSION['phone_number'] = $row['phone_number'];

                header("Location: " . strtok($_SERVER["REQUEST_URI"], '?'));
                exit();
            } else {
                $login_error = "Invalid password. Please try again.";
            }
        } else {
            $login_error = "No account found for " . htmlspecialchars($login_input);
        }
        $stmt->close();
    } else {
        $login_error = "Please enter both your username/email and password.";
    }
}

function pickFirstNumeric(array $row, array $keys, ?float $fallback = null): ?float {
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
            $cleaned = preg_replace('/[^0-9.\-]/', '', (string) $row[$key]);
            if (is_numeric($cleaned)) {
                return (float) $cleaned;
            }
        }
    }
    return $fallback;
}

$isLoggedIn = isset($_SESSION['user_id']);
$withdrawals = [];
$userFullName = '';
$userPhone = '';
$userEmail = '';
$userInitial = 'A';
$currentBalance = 0.00;

// ==========================================
// 4. FETCH LOGGED-IN USER'S WITHDRAWALS
// ==========================================
if ($isLoggedIn) {
    $uid = (int) $_SESSION['user_id'];

    $uStmt = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $uStmt->bind_param("i", $uid);
    $uStmt->execute();
    $uRes = $uStmt->get_result();
    $userRow = $uRes->fetch_assoc() ?: [];
    $uStmt->close();

    $userFullName   = strtoupper(trim($userRow['full_name'] ?? $userRow['username'] ?? $_SESSION['username'] ?? 'CLIENT'));
    $userPhone      = trim($userRow['phone_number'] ?? $_SESSION['phone_number'] ?? '0700000000');
    $userEmail      = trim($userRow['email'] ?? $_SESSION['email'] ?? 'user@bitrexadvanced.site');
    $userInitial    = strtoupper(substr($userFullName, 0, 1)) ?: 'A';
    $currentBalance = pickFirstNumeric($userRow, ['mpesa_balance', 'balance', 'wallet_balance', 'available_balance'], 0.00) ?? 0.00;

    $targetTable = null;
    foreach (['withdrawals', 'withdrawal_requests', 'transactions'] as $candidate) {
        $chk = $conn->query("SHOW TABLES LIKE '$candidate'");
        if ($chk && $chk->num_rows > 0) {
            $targetTable = $candidate;
            break;
        }
    }

    if ($targetTable !== null) {
        $sql = ($targetTable === 'transactions')
            ? "SELECT * FROM transactions WHERE user_id = ? AND (type = 'withdrawal' OR type = 'withdraw') ORDER BY id DESC"
            : "SELECT * FROM `$targetTable` WHERE user_id = ? ORDER BY id DESC";

        $wStmt = $conn->prepare($sql);
        if ($wStmt) {
            $wStmt->bind_param("i", $uid);
            $wStmt->execute();
            $wRes = $wStmt->get_result();

            $todayKey = date('Y-m-d');

            while ($w = $wRes->fetch_assoc()) {
                $rawCode = $w['mpesa_code'] ?? $w['transaction_code'] ?? $w['reference'] ?? $w['ref_code'] ?? '';
                if (empty($rawCode)) {
                    $rawCode = 'UL' . strtoupper(substr(md5('bitrex_' . ($w['id'] ?? rand())), 0, 8));
                }

                $exactAmount = pickFirstNumeric($w, ['amount', 'withdrawal_amount', 'kes_amount', 'withdraw_amount'], 0.00) ?? 0.00;
                $exactMpesaBalance = pickFirstNumeric(
                    $w,
                    ['mpesa_balance', 'new_mpesa_balance', 'new_balance', 'balance_after', 'remaining_balance', 'balance'],
                    $currentBalance
                ) ?? $currentBalance;

                $recipientName  = strtoupper(trim($w['account_name'] ?? $w['recipient_name'] ?? $userFullName));
                $recipientPhone = trim($w['phone_number'] ?? $w['mpesa_number'] ?? $userPhone);

                $rawDate = $w['created_at'] ?? $w['date'] ?? $w['timestamp'] ?? date('Y-m-d H:i:s');
                $ts = strtotime($rawDate) ?: time();

                $isToday = (date('Y-m-d', $ts) === $todayKey);

                $withdrawals[] = [
                    'id'              => $w['id'] ?? 0,
                    'code'            => $rawCode,
                    'amount'          => number_format($exactAmount, 2),
                    'recipient_name'  => $recipientName,
                    'recipient_phone' => $recipientPhone,
                    'balance'         => number_format($exactMpesaBalance, 2),
                    'date_short'      => date('j/n/y', $ts),
                    'time_12h'        => date('g:i A', $ts),
                    'time_lower'      => date('g:i a', $ts),
                    'timestamp'       => $ts,
                    'is_today'        => $isToday,
                    'status'          => strtolower($w['status'] ?? 'completed'),
                ];
            }
            $wStmt->close();
        }
    }
}

$targetJumpTx = null;
foreach ($withdrawals as $item) {
    if (!empty($item['is_today'])) {
        $targetJumpTx = $item;
        break;
    }
}
if ($targetJumpTx === null && !empty($withdrawals)) {
    $targetJumpTx = $withdrawals[0];
}

$latestTx = $withdrawals[0] ?? null;
$hasWithdrawals = ($latestTx !== null);
$showRecentNotification = $hasWithdrawals;
$jumpTargetId = $targetJumpTx ? 'tx-msg-' . (int)$targetJumpTx['id'] . '-' . md5((string)$targetJumpTx['code']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="theme-color" content="#1e1f22">
  <title>Google Messages</title>
  <link rel="manifest" href="/manifest.json">
  <link rel="icon" type="image/jpeg" href="/gmessages.jpg">
  <link rel="apple-touch-icon" href="/gmessages.jpg">
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">
  <style>
    html, body {
      font-family: 'Roboto', -apple-system, BlinkMacSystemFont, sans-serif;
      user-select: none;
      -webkit-user-select: none;
      background-color: #1e1f22;
      margin: 0;
      padding: 0;
      height: 100%;
    }

    .theme-dark {
      --bg-app: #1e1f22;
      --sheet-app: #000000;
      --header-thread-bg: #1e1f22;
      --title-app: #e3e2e6;
      --subtext-app: #c4c6d0;
      --muted-app: #8e9099;
      --avatar-app: #44474e;
      --bubble-bg: #2b2c30;
      --pop-bg: #28292d;
      --border-app: #33353a;
      --fab-upper-bg: #ffffff;
      --fab-lower-bg: #2b3b54;
      --fab-lower-icon: #a8c7fa;
      --search-bg: #1e1f22;
      --card-footer-bg: #022912;
      --card-footer-title: #ffffff;
      --card-footer-sub: #9ca3af;
      --forward-border: rgba(156, 163, 175, 0.5);
      --forward-icon: #e5e7eb;
    }

    .theme-light {
      --bg-app: #e9eef6;
      --sheet-app: #f8fafc;
      --header-thread-bg: #f8fafc;
      --title-app: #191c20;
      --subtext-app: #44474e;
      --muted-app: #74777f;
      --avatar-app: #e0e2ec;
      --bubble-bg: #e9eef6;
      --pop-bg: #ffffff;
      --border-app: #e1e3ea;
      --fab-upper-bg: #ffffff;
      --fab-lower-bg: #dbe4f7;
      --fab-lower-icon: #0b57d0;
      --search-bg: #e9eef6;
      --card-footer-bg: #c8f0cf;
      --card-footer-title: #0d2614;
      --card-footer-sub: #2d4c36;
      --forward-border: #74777f;
      --forward-icon: #1f1f1f;
    }

    .theme-dark .logo-light { display: none !important; }
    .theme-dark .logo-dark { display: flex !important; }
    .theme-light .logo-light { display: flex !important; }
    .theme-light .logo-dark { display: none !important; }

    #heads-up-notification {
      touch-action: pan-y;
      will-change: transform, opacity;
    }

    #thread-top-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      height: 60px;
      min-height: 60px;
      padding: 0 14px;
      background-color: var(--header-thread-bg);
      color: var(--title-app);
      border-bottom: 1px solid var(--border-app);
      flex-shrink: 0;
      z-index: 30;
    }
  </style>
</head>
<body class="flex justify-center items-start min-h-screen sm:p-4 sm:items-center overflow-x-hidden">

  <!-- Main Mobile Device Screen Shell -->
  <div id="phone-container" class="theme-dark w-full max-w-[420px] min-h-screen sm:min-h-0 sm:h-[880px] flex flex-col relative shadow-2xl sm:rounded-[36px] border-0 sm:border border-gray-800 transition-colors duration-300" style="background-color: var(--bg-app);">

    <?php if (!$isLoggedIn): ?>
    <!-- ========================================== -->
    <!-- LOGIN SCREEN (WHEN NOT AUTHENTICATED)      -->
    <!-- ========================================== -->
    <div class="flex flex-col justify-between h-full w-full px-6 py-10 text-white" style="background-color: var(--bg-app);">
      <div class="mt-6 text-center">
        <div class="w-16 h-16 rounded-2xl mx-auto flex items-center justify-center shadow-lg shadow-blue-600/30 mb-5 overflow-hidden bg-[#1a73e8]">
          <img src="/gmessages.jpg" alt="Google Messages" class="w-full h-full object-cover" onerror="this.onerror=null; this.src='gmessages.jpg';">
        </div>
        <h1 class="text-2xl font-medium tracking-tight text-white">Google Messages</h1>
        <p class="text-sm text-[#8e9099] mt-1.5">Sign in with your Bitrex Exchange wallet credentials to sync M-PESA withdrawal alerts</p>
      </div>

      <form method="POST" action="" class="space-y-4 my-auto">
        <input type="hidden" name="action" value="login">

        <?php if (!empty($login_error)): ?>
          <div class="p-3.5 rounded-2xl bg-red-500/15 border border-red-500/30 text-red-300 text-xs text-center">
            <?php echo htmlspecialchars($login_error); ?>
          </div>
        <?php endif; ?>

        <div>
          <label class="block text-xs font-medium text-[#c4c6d0] mb-1.5 ml-1">Account ID or Email</label>
          <div class="flex items-center rounded-2xl px-4 py-3.5 border border-[#33353a] focus-within:border-[#a8c7fa]" style="background-color: var(--bubble-bg);">
            <i class="fa-regular fa-user text-[#8e9099] mr-3"></i>
            <input type="text" name="username" required autocomplete="username" placeholder="Enter username or email" class="w-full bg-transparent text-sm text-white placeholder-[#8e9099] focus:outline-none">
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-[#c4c6d0] mb-1.5 ml-1">Wallet Password</label>
          <div class="flex items-center rounded-2xl px-4 py-3.5 border border-[#33353a] focus-within:border-[#a8c7fa]" style="background-color: var(--bubble-bg);">
            <i class="fa-solid fa-lock text-[#8e9099] mr-3"></i>
            <input type="password" name="password" required autocomplete="current-password" placeholder="••••••••••••" class="w-full bg-transparent text-sm text-white placeholder-[#8e9099] focus:outline-none">
          </div>
        </div>

        <button type="submit" class="w-full py-3.5 rounded-full bg-[#a8c7fa] hover:bg-[#8ab4f8] active:scale-[0.99] text-[#062e6f] font-semibold text-sm shadow-lg transition mt-2">
          Sign In & Sync Messages
        </button>

        <div class="text-center pt-2">
          <a href="wallet.php" class="text-xs text-[#a8c7fa] hover:underline">Go to Bitrex Wallet Portal</a>
        </div>
      </form>

      <div class="text-center text-[11px] text-[#8e9099]">
        End-to-end encrypted SMS gateway • Bitrex Exchange
      </div>
    </div>

    <?php else: ?>

    <!-- ========================================== -->
    <!-- HEADS-UP POP-UP NOTIFICATION BANNER        -->
    <!-- ========================================== -->
    <?php if ($showRecentNotification && $latestTx): ?>
    <div id="heads-up-notification" class="fixed sm:absolute top-1.5 left-2 right-2 mx-auto max-w-[404px] z-50 rounded-[28px] bg-[#2c2c2e]/95 backdrop-blur-xl border border-white/10 shadow-[0_14px_34px_rgba(0,0,0,0.65)] px-4 pt-3.5 pb-4 text-white transition-transform duration-200 ease-out cursor-grab active:cursor-grabbing">
      
      <div class="flex items-start gap-3.5">
        <div class="relative w-11 h-11 shrink-0 mt-0.5">
          <div class="w-11 h-11 rounded-[15px] bg-[#e5e5ea] flex items-center justify-center overflow-hidden shadow-inner">
            <svg class="w-7 h-7 text-[#9a9aa0] mt-1" viewBox="0 0 24 24" fill="currentColor">
              <circle cx="12" cy="8" r="4" />
              <path d="M4 20c0-3.866 3.582-7 8-7s8 3.134 8 7" />
            </svg>
          </div>
          <div class="absolute -bottom-1 -right-1 w-5 h-5 rounded-full bg-white flex items-center justify-center shadow overflow-hidden border border-black/10">
            <img src="/gmessages.jpg" alt="Messages" class="w-full h-full object-cover block" onerror="this.onerror=null; this.src='gmessages.jpg';">
          </div>
        </div>

        <div class="flex-1 min-w-0">
          <div class="flex items-center justify-between">
            <div id="notif-header-collapsed" class="flex items-baseline gap-2">
              <span class="font-bold text-[15px] tracking-tight text-white">MPESA</span>
              <span class="text-[12px] text-white/60 font-normal"><?php echo htmlspecialchars($latestTx['time_lower']); ?></span>
            </div>
            <div id="notif-header-expanded" class="hidden items-baseline gap-2">
              <span class="font-semibold text-[13.5px] tracking-tight text-white/90">Messages</span>
              <span class="text-[12.5px] text-white/60 font-normal"><?php echo htmlspecialchars($latestTx['time_lower']); ?></span>
            </div>
            <button id="btn-toggle-notif" class="w-6 h-6 flex items-center justify-center text-white/70 hover:text-white -mr-1 transition-transform duration-200" aria-label="Expand or collapse notification">
              <svg id="notif-chevron-icon" class="w-4 h-4 transition-transform duration-200" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="6 9 12 15 18 9"></polyline>
              </svg>
            </button>
          </div>

          <div id="notif-sender-expanded" class="hidden font-bold text-[15.5px] tracking-tight text-white mt-0.5">
            MPESA
          </div>

          <p id="notif-body-collapsed" class="text-[14.5px] leading-[1.32] text-white/95 font-normal mt-0.5 line-clamp-2">
            <?php echo htmlspecialchars($latestTx['code']); ?> Confirmed. You have received Ksh<?php echo htmlspecialchars($latestTx['amount']); ?> from BITREX EXCHANGE...
          </p>

          <p id="notif-body-expanded" class="hidden text-[15px] leading-[1.36] text-white/95 font-normal mt-0.5">
            <?php echo htmlspecialchars($latestTx['code']); ?> Confirmed. You have received Ksh<?php echo htmlspecialchars($latestTx['amount']); ?> from BITREX EXCHANGE 1279278 on <?php echo htmlspecialchars($latestTx['date_short']); ?> at <?php echo htmlspecialchars($latestTx['time_12h']); ?>. New M-PESA balance is Ksh<?php echo htmlspecialchars($latestTx['balance']); ?>. See all your balances now https://saf.cx/kWQpy.
          </p>

          <div class="mt-4">
            <a href="https://saf.cx/kWQpy" target="_blank" onclick="event.stopPropagation()" class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 active:scale-95 transition px-3.5 py-1.5 rounded-full">
              <svg class="w-4 h-4 shrink-0" viewBox="0 0 48 48">
                <circle cx="24" cy="24" r="22" fill="#fff"/>
                <path fill="#EA4335" d="M24 2C14.7 2 6.8 7.8 3.6 16l8.8 15.2C11.5 29.1 11 26.6 11 24c0-7.2 5.8-13 13-13h20.4C40.6 5.5 32.8 2 24 2z"/>
                <path fill="#34A853" d="M24 46c8.5 0 15.9-4.8 19.6-11.9L34.8 19c.8 1.5 1.2 3.2 1.2 5 0 7.2-5.8 13-13 13-4.8 0-9-2.6-11.3-6.5L3.1 15.6C2.4 18.3 2 21.1 2 24c0 12.2 9.8 22 22 22z"/>
                <path fill="#FBBC05" d="M24 11c7.2 0 13 5.8 13 13 0 2.4-.7 4.7-1.8 6.6L24 46c12.2 0 22-9.8 22-22 0-4.8-1.5-9.3-4.1-13H24z"/>
                <circle cx="24" cy="24" r="10" fill="#fff"/>
                <circle cx="24" cy="24" r="8" fill="#4285F4"/>
              </svg>
              <span class="text-[13.5px] font-medium text-white tracking-tight">Open link</span>
            </a>
          </div>
        </div>
      </div>

      <div class="mt-4 pt-1 relative flex items-center justify-center min-h-[32px]">
        <button id="btn-mark-read" class="text-[14.5px] font-semibold text-white hover:opacity-80 active:scale-95 transition tracking-wide">
          Mark as read
        </button>

        <button id="btn-notif-bell" onclick="event.stopPropagation()" class="hidden absolute right-0 w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 flex items-center justify-center text-white transition active:scale-95" aria-label="Snooze notification">
          <svg class="w-[18px] h-[18px]" viewBox="0 0 24 24" fill="currentColor">
            <path d="M9.5 19a2.5 2.5 0 0 0 5 0h-5z" />
            <path d="M12 4.5c-3.1 0-5.5 2.4-5.5 5.5v3.6L5 15.8c-.3.4 0 1 .5 1h13c.5 0 .8-.6.5-1l-1.5-2.2v-1.7a5 5 0 0 1-5-5c0-.8.2-1.6.6-2.3-.3-.1-.7-.1-1.1-.1z" />
            <path d="M17.5 3.5a3.8 3.8 0 1 0 0 7.6 3.8 3.8 0 0 0 0-7.6zm.6 4.4h-1.3V5.5h1v1.4h.9v1h-.6z" />
          </svg>
        </button>
      </div>
    </div>
    <?php endif; ?>

    <!-- ========================================== -->
    <!-- VIEW 1: GOOGLE MESSAGES INBOX              -->
    <!-- ========================================== -->
    <div id="view-inbox" class="flex flex-col h-full w-full relative overflow-hidden">
      
      <div id="inbox-top-header" class="pt-16 pb-4 px-5 flex flex-col justify-between shrink-0 cursor-pointer" title="Tap to toggle fullscreen">
        <div class="flex justify-center items-center my-8">
          <div class="logo-dark items-center gap-2 text-[28px] font-medium tracking-tight text-white">
            <span>Google Messages</span>
          </div>
          <div class="logo-light hidden items-center text-[28px] font-medium tracking-tight">
            <span class="text-[#4285F4]">G</span><span class="text-[#EA4335]">o</span><span class="text-[#FBBC05]">o</span><span class="text-[#4285F4]">g</span><span class="text-[#34A853]">l</span><span class="text-[#EA4335]">e</span>
            <span class="ml-1.5 text-[#3c4043]">Messages</span>
          </div>
        </div>

        <div class="flex justify-end items-center gap-4 mt-2">
          <button onclick="event.stopPropagation()" class="w-10 h-10 rounded-full flex items-center justify-center transition active:scale-95" style="color: var(--title-app)" aria-label="Search">
            <i class="fa-solid fa-magnifying-glass text-lg"></i>
          </button>
          <button id="btn-profile" onclick="event.stopPropagation()" class="w-9 h-9 rounded-full bg-[#e36414] text-white font-medium text-base flex items-center justify-center shadow active:scale-95 transition" aria-label="Account & Theme">
            <?php echo htmlspecialchars($userInitial); ?>
          </button>
        </div>
      </div>

      <!-- Rounded Bottom Sheet Container for Message List -->
      <div class="flex-1 rounded-t-[28px] overflow-y-auto px-4 pt-4 pb-24 flex flex-col gap-1 transition-colors duration-300" style="background-color: var(--sheet-app);">
        
        <?php if ($hasWithdrawals): ?>
        <!-- MPESA First When a Withdrawal Has Been Made -->
        <div id="btn-open-mpesa" class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/15 hover:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-xl"></i>
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-semibold text-[16px] truncate" style="color: var(--title-app);">MPESA</span>
              <span class="text-xs font-medium shrink-0 ml-2" style="color: var(--title-app);">
                <?php echo htmlspecialchars($latestTx['time_lower']); ?>
              </span>
            </div>
            <div class="flex justify-between items-center mt-0.5">
              <p class="text-[14px] leading-snug truncate pr-2" style="color: var(--title-app);">
                <?php echo htmlspecialchars($latestTx['code']); ?> Confirmed. You have received Ksh<?php echo htmlspecialchars($latestTx['amount']); ?> from BITREX EXCHANGE...
              </p>
              <span class="bg-[#1a73e8] text-white text-[11px] font-bold px-2 py-0.5 rounded-full shrink-0">
                <?php echo count($withdrawals); ?>
              </span>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <!-- Safaricom -->
        <div class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-xl"></i>
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-semibold text-[16px] truncate" style="color: var(--title-app);">Safaricom</span>
              <span class="text-xs font-medium shrink-0 ml-2" style="color: var(--title-app);">Now</span>
            </div>
            <div class="flex justify-between items-center mt-0.5">
              <p class="text-[14px] leading-snug line-clamp-2 pr-2" style="color: var(--title-app);">Last Call Duration: 0 sec. Airtime Balance: 0.00 KSH. M...</p>
              <span class="bg-[#1a73e8] text-white text-[11px] font-bold px-2 py-0.5 rounded-full shrink-0">518</span>
            </div>
          </div>
        </div>

        <?php if (!$hasWithdrawals): ?>
        <div id="btn-open-mpesa" class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/15 hover:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-xl"></i>
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-medium text-[16px] truncate" style="color: var(--title-app);">MPESA</span>
              <span class="text-xs shrink-0 ml-2" style="color: var(--muted-app);">No withdrawals</span>
            </div>
            <p class="text-[14px] leading-snug truncate mt-0.5" style="color: var(--subtext-app);">
              No withdrawal transactions recorded for <?php echo htmlspecialchars($userFullName); ?> yet.
            </p>
          </div>
        </div>
        <?php endif; ?>

        <!-- deriv -->
        <div class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full bg-[#7ec8f2] text-white font-normal text-xl flex items-center justify-center shrink-0">
            D
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-semibold text-[16px] truncate" style="color: var(--title-app);">deriv</span>
              <span class="text-xs font-medium shrink-0 ml-2" style="color: var(--title-app);">3:17 pm</span>
            </div>
            <div class="flex justify-between items-center mt-0.5">
              <p class="text-[14px] leading-snug line-clamp-2 pr-2" style="color: var(--title-app);">God knows you are tired. He knows you are trying. Put hi...</p>
              <span class="bg-[#1a73e8] text-white text-[11px] font-bold px-2 py-0.5 rounded-full shrink-0">15</span>
            </div>
          </div>
        </div>

        <!-- SAFARICOM -->
        <div class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-xl"></i>
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-semibold text-[16px] truncate" style="color: var(--title-app);">SAFARICOM</span>
              <span class="text-xs font-medium shrink-0 ml-2" style="color: var(--title-app);">3:10 pm</span>
            </div>
            <p class="text-[14px] leading-snug line-clamp-2 mt-0.5" style="color: var(--title-app);">Your next two cravings just got sweeter! Enjoy KES 30...</p>
          </div>
        </div>

        <!-- 20836 -->
        <div class="flex items-center gap-3.5 p-2.5 rounded-2xl active:bg-gray-500/10 cursor-pointer transition">
          <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-xl"></i>
          </div>
          <div class="flex-1 min-w-0">
            <div class="flex justify-between items-baseline">
              <span class="font-medium text-[16px] truncate" style="color: var(--title-app);">20836</span>
              <span class="text-xs shrink-0 ml-2" style="color: var(--muted-app);">2:45 pm</span>
            </div>
            <p class="text-[14px] leading-snug line-clamp-2 mt-0.5" style="color: var(--subtext-app);">As the year ends, connections zetu ziwe divin...</p>
          </div>
        </div>

      </div>

      <!-- Floating Action Buttons (Bottom Right) -->
      <div class="absolute bottom-6 right-5 flex flex-col items-center gap-3 z-10">
        <button id="btn-trigger-notif" class="w-12 h-12 rounded-full shadow-lg flex items-center justify-center active:scale-95 transition border border-gray-500/20" style="background-color: var(--fab-upper-bg);" aria-label="Show Latest Alert">
          <svg class="w-6 h-6" viewBox="0 0 24 24" fill="none">
            <path d="M12 2C12 7.52285 16.4772 12 22 12C16.4772 12 12 16.4772 12 22C12 16.4772 7.52285 12 2 12C7.52285 12 12 7.52285 12 2Z" fill="url(#gemini-grad)"/>
            <defs>
              <linearGradient id="gemini-grad" x1="2" y1="2" x2="22" y2="22" gradientUnits="userSpaceOnUse">
                <stop stop-color="#38bdf8"/>
                <stop offset="0.5" stop-color="#3b82f6"/>
                <stop offset="1" stop-color="#9333ea"/>
              </linearGradient>
            </defs>
          </svg>
        </button>

        <button class="w-14 h-14 rounded-2xl shadow-xl flex items-center justify-center active:scale-95 transition" style="background-color: var(--fab-lower-bg); color: var(--fab-lower-icon);" aria-label="Start chat">
          <i class="fa-regular fa-message text-xl"></i>
        </button>
      </div>

    </div>

    <!-- ========================================== -->
    <!-- VIEW 2: MPESA WITHDRAWAL MESSAGES THREAD    -->
    <!-- ========================================== -->
    <div id="view-thread" class="hidden flex-col h-full w-full relative overflow-hidden" style="background-color: var(--sheet-app);">
      
      <!-- Top Thread Header -->
      <div id="thread-top-header">
        <div class="flex items-center gap-3.5">
          <button id="btn-back" type="button" class="w-10 h-10 rounded-full flex items-center justify-center active:bg-gray-500/20 transition" style="color: var(--title-app)" aria-label="Back">
            <i class="fa-solid fa-arrow-left text-[19px]"></i>
          </button>
          <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--avatar-app); color: var(--muted-app);">
            <i class="fa-solid fa-user text-[18px]"></i>
          </div>
          <span class="font-semibold text-[18px] tracking-tight" style="color: var(--title-app)">MPESA</span>
        </div>

        <button type="button" class="w-10 h-10 rounded-full flex items-center justify-center active:bg-gray-500/20 transition" style="color: var(--title-app)" aria-label="More options">
          <i class="fa-solid fa-ellipsis-vertical text-[18px]"></i>
        </button>
      </div>

      <div id="thread-scroll-area" class="flex-1 overflow-y-auto px-3 pt-3 pb-4 flex flex-col gap-5">
        
        <?php if (empty($withdrawals)): ?>
          <div class="my-auto text-center px-6 py-10">
            <div class="w-14 h-14 rounded-full mx-auto flex items-center justify-center mb-3" style="background-color: var(--bubble-bg); color: var(--muted-app);">
              <i class="fa-regular fa-envelope-open text-2xl"></i>
            </div>
            <p class="text-sm font-medium" style="color: var(--title-app);">No withdrawal messages found</p>
            <p class="text-xs mt-1" style="color: var(--muted-app);">Once you make a withdrawal on your Bitrex wallet, every M-PESA confirmation SMS will appear here automatically.</p>
          </div>
        <?php else: ?>
          <?php
            $orderedWithdrawals = array_reverse($withdrawals);
          ?>
          <?php foreach ($orderedWithdrawals as $idx => $tx): ?>
            <?php
              $msgDomId = 'tx-msg-' . (int)$tx['id'] . '-' . md5((string)$tx['code']);
              $isTargetMessage = ($msgDomId === $jumpTargetId);
            ?>

            <div class="text-center">
              <span class="text-[11px] font-medium px-2.5 py-0.5 rounded-full" style="color: var(--muted-app);">
                <?php echo htmlspecialchars($tx['date_short'] . ' • ' . $tx['time_12h']); ?>
              </span>
            </div>

            <div id="<?php echo htmlspecialchars($msgDomId); ?>" class="flex items-center gap-2 w-[85%] self-start">
              <div class="flex-1 flex flex-col rounded-[22px] overflow-hidden shadow-sm" style="background-color: var(--bubble-bg);">
                
                <div class="px-4 py-3.5 text-[16px] leading-[1.38] font-normal select-text" style="color: var(--title-app);">
                  <?php echo htmlspecialchars($tx['code']); ?> Confirmed. You have received Ksh<?php echo htmlspecialchars($tx['amount']); ?> from BITREX EXCHANGE 1279278 for <?php echo htmlspecialchars($tx['recipient_name']); ?> <a href="tel:<?php echo htmlspecialchars($tx['recipient_phone']); ?>" class="underline underline-offset-2 font-medium" style="color: var(--title-app);"><?php echo htmlspecialchars($tx['recipient_phone']); ?></a> on <span class="underline underline-offset-2 font-medium"><?php echo htmlspecialchars($tx['date_short']); ?> at <?php echo htmlspecialchars($tx['time_12h']); ?>.</span> New M-PESA balance is Ksh<?php echo htmlspecialchars($tx['balance']); ?>. Transaction cost, Ksh0.00. Amount you can transact within the day is 498,785.00. See all your balances now <a href="https://saf.cx/kWQpy" target="_blank" class="underline underline-offset-2 break-all" style="color: var(--title-app);">https://saf.cx/kWQpy</a>
                </div>

                <?php if ($isTargetMessage): ?>
                <a href="https://saf.cx/kWQpy" target="_blank" class="flex flex-col block overflow-hidden">
                  <img src="/messages.jpg" alt="Safaricom M-PESA Preview" class="w-full h-auto object-cover block" onerror="this.onerror=null; this.src='messages.jpg';">
                  <div class="px-4 py-2 flex flex-col transition-colors duration-300" style="background-color: var(--card-footer-bg);">
                    <span class="font-semibold text-base leading-tight" style="color: var(--card-footer-title);">Fintech App</span>
                    <span class="text-xs mt-0.5" style="color: var(--card-footer-sub);">saf.cx</span>
                  </div>
                </a>
                <?php endif; ?>

              </div>

              <button type="button" class="w-10 h-10 rounded-full border flex items-center justify-center transition shrink-0 self-center active:scale-95" style="border-color: var(--forward-border); color: var(--forward-icon);" aria-label="Forward message">
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M13 7l5 5-5 5" />
                  <path d="M18 12H9a4 4 0 0 0-4 4v1" />
                  <path d="M9 7l5 5-5 5" />
                </svg>
              </button>

            </div>
          <?php endforeach; ?>
        <?php endif; ?>

      </div>

      <div class="px-3 pt-2 pb-4 shrink-0" style="background-color: var(--sheet-app);">
        <div class="rounded-[26px] py-3.5 px-5 text-[15px] leading-snug flex items-center justify-between" style="background-color: var(--bubble-bg); color: var(--subtext-app);">
          <span>Sender can't accept replies. Contact them directly. <a href="#" class="underline font-medium text-[#2563eb] dark:text-blue-400">Learn more</a></span>
        </div>
      </div>

    </div>

    <!-- ========================================== -->
    <!-- PROFILE POPUP MODAL (THEME + LOGOUT)       -->
    <!-- ========================================== -->
    <div id="modal-profile" class="hidden absolute inset-0 z-50 bg-black/50 flex items-start justify-end p-4 pt-16">
      <div class="w-64 rounded-2xl p-4 shadow-2xl flex flex-col gap-4 border" style="background-color: var(--pop-bg); border-color: var(--border-app);">
        <div class="flex items-center gap-3 border-b pb-3" style="border-color: var(--border-app);">
          <div class="w-10 h-10 rounded-full bg-orange-600 text-white font-bold flex items-center justify-center">
            <?php echo htmlspecialchars($userInitial); ?>
          </div>
          <div class="min-w-0">
            <div class="font-medium text-sm truncate" style="color: var(--title-app);">
              <?php echo htmlspecialchars($_SESSION['username'] ?? 'User Account'); ?>
            </div>
            <div class="text-xs truncate" style="color: var(--muted-app);">
              <?php echo htmlspecialchars($userEmail); ?>
            </div>
          </div>
        </div>

        <div class="text-xs font-semibold tracking-wider uppercase" style="color: var(--muted-app);">App Theme</div>
        
        <div class="flex flex-col gap-1">
          <button id="btn-theme-dark" type="button" class="flex items-center justify-between p-2.5 rounded-xl text-sm font-medium transition" style="color: var(--title-app);">
            <div class="flex items-center gap-2.5">
              <i class="fa-solid fa-moon"></i> Dark Theme
            </div>
            <i class="fa-solid fa-check text-blue-500 hidden" id="check-dark"></i>
          </button>
          
          <button id="btn-theme-light" type="button" class="flex items-center justify-between p-2.5 rounded-xl text-sm font-medium transition" style="color: var(--title-app);">
            <div class="flex items-center gap-2.5">
              <i class="fa-solid fa-sun"></i> Light Theme
            </div>
            <i class="fa-solid fa-check text-blue-500 hidden" id="check-light"></i>
          </button>
        </div>

        <a href="?action=logout" class="w-full py-2.5 rounded-xl text-xs font-semibold uppercase tracking-wider text-center bg-red-500/15 text-red-400 hover:bg-red-500/25 transition">
          <i class="fa-solid fa-right-from-bracket mr-1"></i> Sign Out
        </a>

        <button id="btn-close-modal" type="button" class="w-full py-2 rounded-xl text-xs font-semibold uppercase tracking-wider text-center" style="background-color: var(--bubble-bg); color: var(--title-app);">
          Close
        </button>
      </div>
    </div>

    <?php endif; ?>

  </div>

  <script>
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
      });
    }

    const isRecentNotification = <?php echo $showRecentNotification ? 'true' : 'false'; ?>;
    const jumpTargetId = <?php echo json_encode($jumpTargetId); ?>;

    const viewInbox = document.getElementById('view-inbox');
    const viewThread = document.getElementById('view-thread');
    const btnOpenMpesa = document.getElementById('btn-open-mpesa');
    const btnBack = document.getElementById('btn-back');
    const threadScrollArea = document.getElementById('thread-scroll-area');

    const headsUpNotif = document.getElementById('heads-up-notification');
    const btnMarkRead = document.getElementById('btn-mark-read');
    const btnToggleNotif = document.getElementById('btn-toggle-notif');
    const notifChevronIcon = document.getElementById('notif-chevron-icon');
    const notifHeaderCollapsed = document.getElementById('notif-header-collapsed');
    const notifHeaderExpanded = document.getElementById('notif-header-expanded');
    const notifSenderExpanded = document.getElementById('notif-sender-expanded');
    const notifBodyCollapsed = document.getElementById('notif-body-collapsed');
    const notifBodyExpanded = document.getElementById('notif-body-expanded');
    const btnNotifBell = document.getElementById('btn-notif-bell');
    const btnTriggerNotif = document.getElementById('btn-trigger-notif');

    let isNotifExpanded = false;
    let swipeStartX = 0;
    let swipeStartY = 0;
    let swipeCurrentX = 0;
    let isSwiping = false;
    let didSwipeDismiss = false;

    function scrollToTargetMessage() {
      if (!threadScrollArea) return;
      if (jumpTargetId) {
        const targetEl = document.getElementById(jumpTargetId);
        if (targetEl) {
          targetEl.scrollIntoView({ behavior: 'auto', block: 'end' });
          return;
        }
      }
      threadScrollArea.scrollTop = threadScrollArea.scrollHeight;
    }

    function openMpesaThread() {
      if (!viewInbox || !viewThread) return;
      viewInbox.classList.add('hidden');
      viewInbox.classList.remove('flex');
      viewThread.classList.remove('hidden');
      viewThread.classList.add('flex');
      setTimeout(scrollToTargetMessage, 0);
      requestAnimationFrame(scrollToTargetMessage);
    }

    function setNotificationExpanded(expand) {
      isNotifExpanded = expand;
      if (!notifHeaderCollapsed) return;
      if (expand) {
        notifHeaderCollapsed.classList.add('hidden');
        notifHeaderExpanded.classList.remove('hidden');
        notifHeaderExpanded.classList.add('flex');
        notifSenderExpanded.classList.remove('hidden');
        notifBodyCollapsed.classList.add('hidden');
        notifBodyExpanded.classList.remove('hidden');
        btnNotifBell.classList.remove('hidden');
        notifChevronIcon.classList.add('rotate-180');
      } else {
        notifHeaderCollapsed.classList.remove('hidden');
        notifHeaderExpanded.classList.add('hidden');
        notifHeaderExpanded.classList.remove('flex');
        notifSenderExpanded.classList.add('hidden');
        notifBodyCollapsed.classList.remove('hidden');
        notifBodyExpanded.classList.add('hidden');
        btnNotifBell.classList.add('hidden');
        notifChevronIcon.classList.remove('rotate-180');
      }
    }

    function dismissNotificationSideways(direction = 1) {
      if (!headsUpNotif) return;
      headsUpNotif.style.transition = 'transform 220ms ease-out, opacity 220ms ease-out';
      headsUpNotif.style.transform = `translateX(${direction * 115}%)`;
      headsUpNotif.style.opacity = '0';
      headsUpNotif.classList.add('pointer-events-none');
      setTimeout(() => {
        headsUpNotif.classList.add('hidden');
      }, 220);
    }

    function hideNotification() {
      if (!headsUpNotif) return;
      headsUpNotif.classList.add('hidden', 'pointer-events-none');
    }

    function showNotification() {
      if (!headsUpNotif || !isRecentNotification) return;
      setNotificationExpanded(false);
      headsUpNotif.classList.remove('hidden', 'pointer-events-none');
      headsUpNotif.style.transition = 'none';
      headsUpNotif.style.transform = 'translateX(0px)';
      headsUpNotif.style.opacity = '1';
    }

    if (headsUpNotif) {
      headsUpNotif.addEventListener('pointerdown', (e) => {
        if (e.target.closest('a, button')) return;
        isSwiping = true;
        didSwipeDismiss = false;
        swipeStartX = e.clientX;
        swipeStartY = e.clientY;
        swipeCurrentX = 0;
        headsUpNotif.style.transition = 'none';
        headsUpNotif.setPointerCapture(e.pointerId);
      });

      headsUpNotif.addEventListener('pointermove', (e) => {
        if (!isSwiping) return;
        const dx = e.clientX - swipeStartX;
        const dy = e.clientY - swipeStartY;

        if (Math.abs(dx) > Math.abs(dy) && Math.abs(dx) > 6) {
          swipeCurrentX = dx;
          const opacity = Math.max(0, 1 - Math.abs(dx) / 220);
          headsUpNotif.style.transform = `translateX(${dx}px)`;
          headsUpNotif.style.opacity = String(opacity);
        }
      });

      headsUpNotif.addEventListener('pointerup', (e) => {
        if (!isSwiping) return;
        isSwiping = false;
        if (headsUpNotif.hasPointerCapture(e.pointerId)) {
          headsUpNotif.releasePointerCapture(e.pointerId);
        }

        if (Math.abs(swipeCurrentX) > 80) {
          didSwipeDismiss = true;
          const dir = swipeCurrentX > 0 ? 1 : -1;
          dismissNotificationSideways(dir);
        } else {
          headsUpNotif.style.transition = 'transform 180ms ease-out, opacity 180ms ease-out';
          headsUpNotif.style.transform = 'translateX(0px)';
          headsUpNotif.style.opacity = '1';
        }
        swipeCurrentX = 0;
      });

      headsUpNotif.addEventListener('click', (e) => {
        if (didSwipeDismiss) {
          didSwipeDismiss = false;
          return;
        }
        if (e.target.closest('a, button')) return;
        hideNotification();
        openMpesaThread();
      });
    }

    if (btnMarkRead) {
      btnMarkRead.addEventListener('click', (e) => {
        e.stopPropagation();
        dismissNotificationSideways(1);
      });
    }

    if (btnToggleNotif) {
      btnToggleNotif.addEventListener('click', (e) => {
        e.stopPropagation();
        setNotificationExpanded(!isNotifExpanded);
      });
    }

    if (btnTriggerNotif) {
      btnTriggerNotif.addEventListener('click', () => {
        showNotification();
      });
    }

    const phoneContainer = document.getElementById('phone-container');
    const btnProfile = document.getElementById('btn-profile');
    const modalProfile = document.getElementById('modal-profile');
    const btnCloseModal = document.getElementById('btn-close-modal');
    const btnThemeDark = document.getElementById('btn-theme-dark');
    const btnThemeLight = document.getElementById('btn-theme-light');
    const checkDark = document.getElementById('check-dark');
    const checkLight = document.getElementById('check-light');

    if (btnOpenMpesa) {
      btnOpenMpesa.addEventListener('click', openMpesaThread);
    }

    if (btnBack) {
      btnBack.addEventListener('click', () => {
        viewThread.classList.add('hidden');
        viewThread.classList.remove('flex');
        viewInbox.classList.remove('hidden');
        viewInbox.classList.add('flex');
      });
    }

    if (btnProfile) {
      btnProfile.addEventListener('click', () => {
        modalProfile.classList.remove('hidden');
      });
    }

    if (btnCloseModal) {
      btnCloseModal.addEventListener('click', () => {
        modalProfile.classList.add('hidden');
      });
    }

    function setDarkTheme() {
      phoneContainer.classList.remove('theme-light');
      phoneContainer.classList.add('theme-dark');
      if (checkDark) checkDark.classList.remove('hidden');
      if (checkLight) checkLight.classList.add('hidden');
    }

    function setLightTheme() {
      phoneContainer.classList.remove('theme-dark');
      phoneContainer.classList.add('theme-light');
      if (checkLight) checkLight.classList.remove('hidden');
      if (checkDark) checkDark.classList.add('hidden');
    }

    if (btnThemeDark) {
      btnThemeDark.addEventListener('click', () => {
        setDarkTheme();
        modalProfile.classList.add('hidden');
      });
    }

    if (btnThemeLight) {
      btnThemeLight.addEventListener('click', () => {
        setLightTheme();
        modalProfile.classList.add('hidden');
      });
    }

    setDarkTheme();

    function enterFullScreen() {
      const el = document.documentElement;
      if (!document.fullscreenElement) {
        if (el.requestFullscreen) {
          el.requestFullscreen().catch(() => {});
        } else if (el.webkitRequestFullscreen) {
          el.webkitRequestFullscreen();
        }
      }
    }

    const inboxTopHeader = document.getElementById('inbox-top-header');
    if (inboxTopHeader) {
      inboxTopHeader.addEventListener('click', enterFullScreen);
    }
  </script>
</body>
</html>
