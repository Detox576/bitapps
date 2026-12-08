<?php
// ==========================================
// BINANCE DASHBOARD - FULL UI + DYNAMIC MYSQL
// ==========================================
ob_start();
ini_set('session.gc_maxlifetime', 31536000);
session_set_cookie_params([
    'lifetime' => 31536000,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$host = getenv('DB_HOST') ?: 'bitrex-dennyfx314-b857.i.aivencloud.com';
$db   = getenv('DB_NAME') ?: 'defaultdb';
$user = getenv('DB_USER') ?: 'avnadmin';
$pass = getenv('DB_PASS') ?: 'AVNS_0WDvowbEwkR_U8I0d0Y';

$portEnv = getenv('DB_PORT');
$port    = ($portEnv !== false && $portEnv !== '') ? (int)$portEnv : 27964;

$conn = mysqli_init();
$conn->ssl_set(null, null, null, null, null);
@$conn->real_connect($host, $user, $pass, $db, $port, null, MYSQLI_CLIENT_SSL);

if ($conn->connect_error) {
    die("Database Connection Failed: " . $conn->connect_error);
}

const NOTIFIABLE_CATEGORIES = [
    'Deposit',
    'Withdraw',
    'P2P',
    'Fiat',
    'Convert',
    'Transfer',
    'Distribution',
    'Earn',
];

const REMEMBER_COOKIE_NAME = 'binance_remember_uid';
const REMEMBER_SECRET = 'bn_remember_9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c';

function sign_remember_user_id(int $userId): string {
    $sig = hash_hmac('sha256', (string)$userId, REMEMBER_SECRET);
    return $userId . '.' . $sig;
}

function verify_remember_user_id(?string $cookieVal): int {
    if (!$cookieVal || strpos($cookieVal, '.') === false) {
        return 0;
    }
    [$uidStr, $sig] = explode('.', $cookieVal, 2);
    if (!ctype_digit($uidStr) || $sig === '') {
        return 0;
    }
    $expected = hash_hmac('sha256', $uidStr, REMEMBER_SECRET);
    if (!hash_equals($expected, $sig)) {
        return 0;
    }
    return (int)$uidStr;
}

function set_remember_login_cookie(int $userId): void {
    setcookie(REMEMBER_COOKIE_NAME, sign_remember_user_id($userId), [
        'expires' => time() + 31536000,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_remember_login_cookie(): void {
    setcookie(REMEMBER_COOKIE_NAME, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function normalize_history_category(string $rawCategory): string {
    $clean = trim($rawCategory);
    if (strcasecmp($clean, 'Fiat Buy & Sell') === 0) {
        return 'Fiat';
    }
    foreach (NOTIFIABLE_CATEGORIES as $cat) {
        if (strcasecmp($clean, $cat) === 0) {
            return $cat;
        }
    }
    return $clean;
}

function is_notifiable_category(string $category): bool {
    return in_array(normalize_history_category($category), NOTIFIABLE_CATEGORIES, true);
}

function parse_amount_and_asset(string $rawAmount, string $fallbackAsset = 'USDT'): array {
    $trimmed = trim($rawAmount);
    if ($trimmed === '') {
        return ['numberStr' => '0', 'asset' => $fallbackAsset];
    }
    $clean = ltrim($trimmed, '+-');
    if (preg_match('/^([\d,]+(?:\.\d+)?)\s*([A-Za-z0-9]+)?$/', $clean, $m)) {
        $numStr = str_replace(',', '', $m[1]);
        $num = (float)$numStr;
        $asset = !empty($m[2]) ? strtoupper(trim($m[2])) : $fallbackAsset;
        $decimals = (floor($num) == $num) ? 0 : min(8, strlen(substr(strrchr($numStr, '.'), 1)));
        $numberStr = number_format($num, $decimals, '.', '');
        return ['numberStr' => $numberStr, 'asset' => $asset];
    }
    return ['numberStr' => $clean, 'asset' => $fallbackAsset];
}

function format_deposit_amount_display(string $rawAmount): string {
    $parsed = parse_amount_and_asset($rawAmount, 'USDT');
    $trimmed = trim($rawAmount);
    $prefix = str_starts_with($trimmed, '-') ? '-' : '+';
    return $prefix . $parsed['numberStr'] . ' ' . $parsed['asset'];
}

function build_history_item_array(array $row): array {
    $normalizedCategory = normalize_history_category((string)($row['category'] ?? 'Deposit'));
    $isDeposit = ($normalizedCategory === 'Deposit');
    $rawAmount = (string)($row['amount'] ?? '');
    $parsedAmt = parse_amount_and_asset($rawAmount, 'USDT');

    $displayAmount = $isDeposit ? format_deposit_amount_display($rawAmount) : $rawAmount;
    $displayTitle = $isDeposit
        ? ((trim((string)($row['title'] ?? '')) !== '') ? (string)$row['title'] : 'Deposit')
        : ((trim((string)($row['title'] ?? '')) !== '') ? (string)$row['title'] : $normalizedCategory);

    return [
        'id'          => (int)($row['id'] ?? 0),
        'ts'          => (int)($row['ts'] ?? 0),
        'category'    => $normalizedCategory,
        'asset'       => $parsedAmt['asset'],
        'amountValue' => $parsedAmt['numberStr'],
        'title'       => $displayTitle,
        'date'        => (string)($row['date_formatted'] ?? ''),
        'amount'      => $displayAmount,
        'subAmount'   => $isDeposit ? '' : (string)($row['sub_amount'] ?? ''),
        'status'      => (string)($row['status'] ?? 'Processing'),
        'network'     => (string)($row['network'] ?? 'TRX'),
        'address'     => (string)($row['address'] ?? ''),
        'txid'        => (string)($row['txid'] ?? ''),
        'wallet'      => (string)($row['wallet'] ?? 'Spot Wallet'),
        'amountClass' => (stripos((string)($row['status'] ?? ''), 'complet') !== false || stripos((string)($row['status'] ?? ''), 'success') !== false)
            ? 'text-brandGreen'
            : 'text-textMuted',
    ];
}

function get_user_profile_state(mysqli $conn, int $userId): array {
    $state = [
        'usdt_balance'      => 26000.0,
        'kes_rate'          => 130.20,
        'today_pnl_usdt'    => -3.45622120,
        'prior_base_usdt'   => 70.0,
        'selected_currency' => 'USDT',
    ];

    $stmt = $conn->prepare("SELECT usdt_balance, kes_rate, today_pnl_usdt, prior_base_usdt, selected_currency
                            FROM binance_user_profiles
                            WHERE user_id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row) {
            $state['usdt_balance']      = (float)($row['usdt_balance'] ?? 26000.0);
            $state['kes_rate']          = (float)($row['kes_rate'] ?? 130.20);
            $state['today_pnl_usdt']    = (float)($row['today_pnl_usdt'] ?? -3.45622120);
            $state['prior_base_usdt']   = (float)($row['prior_base_usdt'] ?? 70.0);
            $state['selected_currency'] = !empty($row['selected_currency']) ? (string)$row['selected_currency'] : 'USDT';
        }
    }

    return $state;
}

function get_latest_notifiable_tx_for_user(mysqli $conn, int $userId): ?array {
    $placeholders = implode(',', array_fill(0, count(NOTIFIABLE_CATEGORIES), '?'));
    $sql = "SELECT id, category, title, amount, sub_amount, status, network, address, txid, wallet,
                   UNIX_TIMESTAMP(created_at) AS ts,
                   DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS date_formatted
            FROM binance_user_history
            WHERE user_id = ? AND category IN ($placeholders)
            ORDER BY created_at DESC, id DESC
            LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $types = 'i' . str_repeat('s', count(NOTIFIABLE_CATEGORIES));
    $params = array_merge([$userId], NOTIFIABLE_CATEGORIES);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return null;
    }
    return build_history_item_array($row);
}

function resolve_current_user_id(): int {
    $uid = (int)($_SESSION['binance_user_id'] ?? 0);
    if ($uid > 0) {
        return $uid;
    }
    $rememberUid = verify_remember_user_id($_COOKIE[REMEMBER_COOKIE_NAME] ?? null);
    if ($rememberUid > 0) {
        $_SESSION['binance_user_id'] = $rememberUid;
        return $rememberUid;
    }
    return 0;
}

if (isset($_GET['api']) && $_GET['api'] === 'update_currency') {
    header('Content-Type: application/json; charset=utf-8');
    $uid = resolve_current_user_id();
    $currency = trim($_GET['currency'] ?? 'USDT');
    $validCurrencies = ['BTC', 'ETH', 'BNB', 'USDT', 'KES'];
    if ($uid > 0 && in_array($currency, $validCurrencies, true)) {
        $stmt = $conn->prepare("INSERT INTO binance_user_profiles (user_id, selected_currency) VALUES (?, ?) ON DUPLICATE KEY UPDATE selected_currency = ?");
        if ($stmt) {
            $stmt->bind_param("iss", $uid, $currency, $currency);
            $stmt->execute();
        }
    }
    echo json_encode(['ok' => true, 'currency' => $currency]);
    exit();
}

if (isset($_GET['api']) && $_GET['api'] === 'balance') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $uid = resolve_current_user_id();
    if ($uid <= 0) {
        echo json_encode(['ok' => false]);
        exit();
    }
    try {
        $profile = get_user_profile_state($conn, $uid);
        $latestTx = get_latest_notifiable_tx_for_user($conn, $uid);
        echo json_encode([
            'ok' => true,
            'balance' => $profile,
            'latestTransaction' => $latestTx,
        ]);
    } catch (mysqli_sql_exception $e) {
        error_log("Balance API error: " . $e->getMessage());
        echo json_encode(['ok' => false]);
    }
    exit();
}

if (isset($_GET['api']) && ($_GET['api'] === 'latest_deposit' || $_GET['api'] === 'latest_transaction')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $uid = resolve_current_user_id();
    if ($uid <= 0) {
        echo json_encode(['ok' => false, 'latestTransaction' => null]);
        exit();
    }
    try {
        $latestTx = get_latest_notifiable_tx_for_user($conn, $uid);
        echo json_encode([
            'ok' => true,
            'latestTransaction' => $latestTx,
            'latestDeposit' => ($latestTx && $latestTx['category'] === 'Deposit') ? $latestTx : null,
        ]);
    } catch (mysqli_sql_exception $e) {
        error_log("Latest transaction API error: " . $e->getMessage());
        echo json_encode(['ok' => false, 'latestTransaction' => null]);
    }
    exit();
}

$error_message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = trim($_POST['password'] ?? '');

    if (!empty($identifier) && !empty($password)) {
        $stmt = $conn->prepare("SELECT id, password FROM users WHERE username = ? OR email = ?");
        $stmt->bind_param("ss", $identifier, $identifier);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($row = $res->fetch_assoc()) {
            if (password_verify($password, $row['password'])) {
                $loggedInId = (int)$row['id'];
                session_regenerate_id(true);
                $_SESSION['binance_user_id'] = $loggedInId;
                set_remember_login_cookie($loggedInId);
                header("Location: " . $_SERVER['PHP_SELF']);
                exit();
            } else {
                $error_message = "Invalid security credentials supplied.";
            }
        } else {
            $error_message = "User profile not found.";
        }
    }
}

if (isset($_GET['logout'])) {
    unset($_SESSION['binance_user_id']);
    clear_remember_login_cookie();
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit();
}

$user_id = resolve_current_user_id();
$is_logged_in = $user_id > 0;

$user_name = 'User';
$usdt_balance = 26000.0;
$kes_rate = 130.20;
$today_pnl_usdt = -3.45622120;
$prior_base_usdt = 70.0;
$selected_currency = 'USDT';

$overall_history = [];
$deposit_history = [];
$latest_notifiable_tx = null;

if ($is_logged_in) {
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS binance_user_profiles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            usdt_balance DECIMAL(18, 8) NOT NULL DEFAULT 26000.00000000,
            kes_rate DECIMAL(12, 4) NOT NULL DEFAULT 130.2000,
            today_pnl_usdt DECIMAL(18, 8) NOT NULL DEFAULT -3.45622120,
            prior_base_usdt DECIMAL(18, 8) NOT NULL DEFAULT 70.00000000,
            selected_currency VARCHAR(10) NOT NULL DEFAULT 'USDT',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");

        $conn->query("CREATE TABLE IF NOT EXISTS binance_user_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            category VARCHAR(32) NOT NULL DEFAULT 'Deposit',
            title VARCHAR(120) NOT NULL,
            amount VARCHAR(64) NOT NULL,
            sub_amount VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(32) NOT NULL DEFAULT 'Processing',
            network VARCHAR(32) NOT NULL DEFAULT 'TRX',
            address VARCHAR(128) NOT NULL DEFAULT '',
            txid VARCHAR(128) NOT NULL DEFAULT '',
            wallet VARCHAR(64) NOT NULL DEFAULT 'Spot Wallet',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_category (user_id, category, created_at)
        )");

        $u_stmt = $conn->prepare("SELECT u.username, u.full_name, p.usdt_balance, p.kes_rate, p.today_pnl_usdt, p.prior_base_usdt, p.selected_currency
                                  FROM users u
                                  LEFT JOIN binance_user_profiles p ON u.id = p.user_id
                                  WHERE u.id = ? LIMIT 1");
        if ($u_stmt) {
            $u_stmt->bind_param("i", $user_id);
            $u_stmt->execute();
            $u_row = $u_stmt->get_result()->fetch_assoc();
            if ($u_row) {
                $user_name         = !empty($u_row['full_name']) ? $u_row['full_name'] : $u_row['username'];
                $usdt_balance      = (float)($u_row['usdt_balance'] ?? 26000.0);
                $kes_rate          = (float)($u_row['kes_rate'] ?? 130.20);
                $today_pnl_usdt    = (float)($u_row['today_pnl_usdt'] ?? -3.45622120);
                $prior_base_usdt   = (float)($u_row['prior_base_usdt'] ?? 70.0);
                $selected_currency = !empty($u_row['selected_currency']) ? (string)$u_row['selected_currency'] : 'USDT';
            }
        }

        $h_stmt = $conn->prepare("SELECT id, category, title, amount, sub_amount, status, network, address, txid, wallet,
                                         UNIX_TIMESTAMP(created_at) AS ts,
                                         DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS date_formatted
                                  FROM binance_user_history
                                  WHERE user_id = ?
                                  ORDER BY created_at DESC, id DESC");
        if ($h_stmt) {
            $h_stmt->bind_param("i", $user_id);
            $h_stmt->execute();
            $h_res = $h_stmt->get_result();
            while ($row = $h_res->fetch_assoc()) {
                $item = build_history_item_array($row);
                $isDeposit = ($item['category'] === 'Deposit');

                if ($isDeposit) {
                    $deposit_history[] = $item;
                }
                if ($latest_notifiable_tx === null && is_notifiable_category($item['category'])) {
                    $latest_notifiable_tx = $item;
                }
                $overall_history[] = $item;
            }
        }
    } catch (mysqli_sql_exception $e) {
        error_log("Binance dashboard DB query error: " . $e->getMessage());
    }
}

$pnl_percent_str = ($prior_base_usdt != 0)
    ? number_format(($today_pnl_usdt / $prior_base_usdt) * 100, 2)
    : '0.00';
$pnl_sign_str = ($today_pnl_usdt < 0) ? '-' : '+';
$initial_pnl_display = $pnl_sign_str . number_format(abs($today_pnl_usdt), 8, '.', '') . ' USDT (' . $pnl_percent_str . '%)';
$initial_notif_count = ($latest_notifiable_tx !== null) ? 2 : 0;
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#1e2329">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Binance">
    <link rel="manifest" href="./manifest.json">
    <link rel="icon" type="image/jpeg" href="./binance.jpg">
    <link rel="apple-touch-icon" sizes="192x192" href="./binance.jpg">
    <link rel="apple-touch-icon" sizes="512x512" href="./binance.jpg">
    <title>Binance</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        bgDark: '#1e2329',
                        cardDark: '#262b33',
                        surfaceDark: '#303640',
                        brandYellow: '#FCD535',
                        brandGreen: '#0ECB81',
                        brandRed: '#F6465D',
                        textMuted: '#8d95a2',
                        textLight: '#eef1f5'
                    }
                }
            }
        }
    </script>
    <style>
        :root {
            --dash-bg: #1e2329;
            --dash-card: #262b33;
            --dash-surface: #303640;
            --dash-border: #2c313a;
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
            --header-top-pad: calc(env(safe-area-inset-top, 0px) + 28px);
        }

        html, body {
            overscroll-behavior-y: none;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: var(--dash-bg);
            color: #eef1f5;
        }

        button, [role="button"] {
            touch-action: manipulation;
        }

        .scroll-panel {
            overscroll-behavior-y: none;
            touch-action: pan-y;
            -webkit-overflow-scrolling: touch;
        }

        .scroll-locked {
            overflow: hidden !important;
            touch-action: none !important;
        }

        .no-scrollbar::-webkit-scrollbar {
            display: none;
        }
        .no-scrollbar {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }

        @keyframes mascotFaceLookSequence {
            0%, 16% { transform: translate3d(0px, 0px, 0); }
            28%, 52% { transform: translate3d(-4.2px, 0.4px, 0); }
            66%, 80% { transform: translate3d(0px, 0px, 0); }
            84%, 90% { transform: translate3d(0px, 0px, 0) scaleY(0.1); }
            94%, 100% { transform: translate3d(0px, 0px, 0) scaleY(1); }
        }

        .mascot-face-group {
            transform-box: fill-box;
            transform-origin: center;
            animation: mascotFaceLookSequence 5.2s infinite ease-in-out;
            will-change: transform;
        }

        .reload-emblem-svg {
            width: 30px;
            height: 30px;
            overflow: visible;
            will-change: transform, opacity;
        }

        .reload-solid-core {
            transform-box: fill-box;
            transform-origin: center;
            opacity: 1;
            transform: rotate(45deg) scale(0.95);
            transition: transform 0.22s ease-out, opacity 0.22s ease-out;
            will-change: transform, opacity;
        }

        .reload-part {
            transform-box: fill-box;
            transform-origin: center;
            opacity: 0;
            transform: scale(0.55);
            transition: transform 0.22s ease-out, opacity 0.22s ease-out;
            will-change: transform, opacity;
        }

        @keyframes solidDiamondShrinkThenSplit {
            0% {
                transform: rotate(45deg) scale(0.95);
                opacity: 1;
            }
            48% {
                transform: rotate(45deg) scale(0.56);
                opacity: 0.92;
            }
            72% {
                transform: rotate(45deg) scale(0.4);
                opacity: 0;
            }
            100% {
                transform: rotate(45deg) scale(0.4);
                opacity: 0;
            }
        }

        @keyframes splitTopSeparate {
            0%, 42% {
                transform: translate3d(0px, 2px, 0) scale(0.58);
                opacity: 0;
            }
            64% {
                transform: translate3d(0px, -1px, 0) scale(0.84);
                opacity: 0.88;
            }
            100% {
                transform: translate3d(0px, -3.5px, 0) scale(0.95);
                opacity: 1;
            }
        }

        @keyframes splitBottomSeparate {
            0%, 42% {
                transform: translate3d(0px, -2px, 0) scale(0.58);
                opacity: 0;
            }
            64% {
                transform: translate3d(0px, 1px, 0) scale(0.84);
                opacity: 0.88;
            }
            100% {
                transform: translate3d(0px, 3px, 0) scale(0.92);
                opacity: 1;
            }
        }

        @keyframes splitLeftSeparate {
            0%, 42% {
                transform: translate3d(2px, 0px, 0) scale(0.58);
                opacity: 0;
            }
            64% {
                transform: translate3d(-1px, 0px, 0) scale(0.84);
                opacity: 0.88;
            }
            100% {
                transform: translate3d(-4px, 0px, 0) scale(0.95);
                opacity: 1;
            }
        }

        @keyframes splitRightSeparate {
            0%, 42% {
                transform: translate3d(-2px, 0px, 0) scale(0.58);
                opacity: 0;
            }
            64% {
                transform: translate3d(1px, 0px, 0) scale(0.84);
                opacity: 0.88;
            }
            100% {
                transform: translate3d(4px, 0px, 0) scale(0.95);
                opacity: 1;
            }
        }

        @keyframes splitCenterReveal {
            0%, 45% {
                transform: scale(0.58);
                opacity: 0;
            }
            70% {
                transform: scale(0.84);
                opacity: 0.92;
            }
            100% {
                transform: scale(0.95);
                opacity: 1;
            }
        }

        .emblem-morphing .reload-solid-core {
            transition: none;
            animation: solidDiamondShrinkThenSplit 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .emblem-morphing .reload-part-top {
            transition: none;
            animation: splitTopSeparate 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .emblem-morphing .reload-part-bottom {
            transition: none;
            animation: splitBottomSeparate 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .emblem-morphing .reload-part-left {
            transition: none;
            animation: splitLeftSeparate 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .emblem-morphing .reload-part-right {
            transition: none;
            animation: splitRightSeparate 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .emblem-morphing .reload-part-center {
            transition: none;
            animation: splitCenterReveal 1.65s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
        }

        .home-header-slot {
            position: relative;
            height: calc(44px + var(--header-top-pad));
            padding-top: var(--header-top-pad);
            background: var(--dash-bg);
            border: none !important;
            box-shadow: none !important;
            overflow: visible;
        }

        #homeTopHeader {
            position: relative;
            background: var(--dash-bg);
            border: none !important;
            box-shadow: none !important;
            transition: opacity 0.2s ease, transform 0.2s ease;
            will-change: opacity, transform;
        }

        #homeReloadEmblem {
            position: absolute;
            top: calc(var(--header-top-pad) + 4px);
            left: 0;
            right: 0;
            height: 36px;
            background: transparent;
            border: none !important;
            box-shadow: none !important;
            transition: opacity 0.2s ease, transform 0.2s ease;
            will-change: opacity, transform;
        }

        #homePullBody {
            transition: transform 0.22s cubic-bezier(0.25, 0.1, 0.25, 1);
            will-change: transform;
        }

        .pull-dragging #homeTopHeader,
        .pull-dragging #homeReloadEmblem,
        .pull-dragging #homePullBody,
        .pull-dragging .reload-part,
        .pull-dragging .reload-solid-core {
            transition: none !important;
        }

        .dash-screen-bg {
            background-color: var(--dash-bg) !important;
        }

        .dash-card-bg {
            background-color: var(--dash-card) !important;
            border-color: var(--dash-border) !important;
        }

        .dash-surface-bg {
            background-color: var(--dash-surface) !important;
        }

        .ticker-transition {
            transition: transform 0.4s ease-in-out, opacity 0.4s ease-in-out;
        }

        @keyframes flashUp {
            0% { color: #0ECB81; background-color: rgba(14, 203, 129, 0.14); }
            100% { color: #ffffff; background-color: transparent; }
        }

        @keyframes flashDown {
            0% { color: #F6465D; background-color: rgba(246, 70, 93, 0.14); }
            100% { color: #ffffff; background-color: transparent; }
        }

        .price-flash-up {
            animation: flashUp 0.7s ease-out;
            border-radius: 6px;
            padding: 0 3px;
        }

        .price-flash-down {
            animation: flashDown 0.7s ease-out;
            border-radius: 6px;
            padding: 0 3px;
        }

        #phoneNotificationShade {
            transition: transform 0.32s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.25s ease;
            will-change: transform, opacity;
        }

        .shade-closed {
            transform: translateY(-100%);
            opacity: 0;
            pointer-events: none;
        }

        .shade-open {
            transform: translateY(0%);
            opacity: 1;
            pointer-events: auto;
        }
    </style>
</head>
<body class="dash-screen-bg text-textLight flex items-start justify-center min-h-screen m-0" onclick="handleGlobalClick(event)">

    <div id="mobileFrame" class="dash-screen-bg w-full max-w-[420px] h-[100dvh] sm:h-[880px] sm:my-auto sm:rounded-[36px] overflow-hidden flex flex-col shadow-2xl relative border-0">

<?php if (!$is_logged_in): ?>
        <div id="loginScreen" class="w-full h-full bg-[#1e2329] flex flex-col items-center justify-center p-6 z-50">
            <div class="w-full max-w-sm border border-[#262b33] bg-[#262b33] rounded-3xl p-6 shadow-2xl space-y-5">
                <div class="text-center space-y-2">
                    <div class="w-12 h-12 rounded-2xl bg-brandYellow text-gray-950 flex items-center justify-center mx-auto text-xl font-bold shadow-md">
                        <svg class="w-8 h-8" viewBox="0 0 48 48" fill="#1e2329">
                            <path d="M24 5.5L36.5 18L32.3 22.2L24 13.9L15.7 22.2L11.5 18L24 5.5Z"/>
                            <path d="M24 42.5L11.5 30L15.7 25.8L24 34.1L32.3 25.8L36.5 30L24 42.5Z"/>
                            <path d="M24 19.6L28.4 24L24 28.4L19.6 24L24 19.6Z"/>
                        </svg>
                    </div>
                    <h1 class="text-xl font-bold text-white">Binance Login</h1>
                    <p class="text-xs text-textMuted">Enter your details once to save your session on this device.</p>
                </div>

                <?php if (!empty($error_message)): ?>
                    <div class="p-3 bg-red-500/10 border border-red-500/30 text-red-400 text-xs rounded-xl flex items-center gap-2">
                        <span>⚠️ <?php echo htmlspecialchars($error_message); ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" class="space-y-4">
                    <input type="hidden" name="action" value="login">
                    <div>
                        <label class="block text-[11px] font-bold text-textMuted uppercase tracking-wider mb-1">Username / Email</label>
                        <input type="text" name="identifier" required placeholder="e.g. danny" class="w-full px-3.5 py-2.5 rounded-xl bg-[#1e2329] border border-[#343b46] text-xs text-white focus:outline-none focus:border-brandYellow">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-textMuted uppercase tracking-wider mb-1">Password</label>
                        <input type="password" name="password" required placeholder="••••••••••••" class="w-full px-3.5 py-2.5 rounded-xl bg-[#1e2329] border border-[#343b46] text-xs text-white focus:outline-none focus:border-brandYellow">
                    </div>
                    <button type="submit" class="w-full py-3 bg-brandYellow text-gray-950 font-bold text-xs rounded-xl shadow-md hover:brightness-105 transition cursor-pointer">
                        Log In
                    </button>
                </form>
            </div>
        </div>
<?php else: ?>

        <!-- ==================== PHONE NOTIFICATION PANEL ==================== -->
        <div id="phoneNotificationShade" class="shade-closed absolute inset-0 z-50 flex flex-col bg-[#d4d4d8] text-[#111827] select-none">
            <div style="padding-top: calc(16px + var(--header-top-pad));" class="px-5 pb-2 flex items-center justify-between shrink-0">
                <div>
                    <div id="shadeClockText" class="text-2xl font-bold tracking-tight text-[#111827] leading-none">21:29</div>
                    <div id="shadeDateText" class="text-xs text-[#4b5563] mt-1">Sat, 28 Nov</div>
                </div>
                <div class="flex items-center gap-2">
                    <button id="shadeEnableSystemBtn" type="button" onclick="handleUserGestureNotificationRequest(true)" class="hidden text-[11px] font-bold bg-[#1e2329] text-[#FCD535] px-2.5 py-1 rounded-full cursor-pointer">
                        Enable Alerts
                    </button>
                    <span id="shadeSavedBadge" class="text-[11px] font-semibold bg-black/10 text-[#111827] px-2.5 py-1 rounded-full">
                        <?php echo $initial_notif_count; ?> Saved
                    </span>
                    <button type="button" onclick="closeNotificationShade()" class="w-8 h-8 rounded-full bg-black/10 hover:bg-black/15 flex items-center justify-center text-[#111827] transition cursor-pointer" aria-label="Close Notification Panel">
                        <svg class="w-4 h-4 fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m5 15 7-7 7 7"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="px-5 pt-1 pb-1.5 flex items-center justify-between shrink-0">
                <span id="shadeGroupTitle" class="text-xs font-bold tracking-wide text-[#1f2937]"><?php echo ($latest_notifiable_tx !== null) ? 'Binance' : ''; ?></span>
            </div>

            <div id="shadeNotificationsList" class="scroll-panel flex-1 overflow-y-auto no-scrollbar px-3.5 py-1 space-y-2.5"></div>

            <div style="padding-bottom: calc(14px + var(--safe-bottom));" class="px-5 pt-3 flex items-center justify-between shrink-0">
                <button type="button" onclick="handleUserGestureNotificationRequest(true)" class="px-5 py-2.5 rounded-full bg-white/75 hover:bg-white text-xs font-semibold text-[#111827] shadow-sm transition cursor-pointer">
                    Notification settings
                </button>
                <button type="button" onclick="clearShadeNotifications()" class="px-6 py-2.5 rounded-full bg-white/75 hover:bg-white text-xs font-semibold text-[#111827] shadow-sm transition cursor-pointer">
                    Clear
                </button>
            </div>
        </div>

        <!-- 4-SECOND SPLASH SCREEN -->
        <div id="splashScreen" class="dash-screen-bg absolute inset-0 z-50 flex flex-col items-center justify-center transition-opacity duration-500 ease-out select-none">
            <div class="flex flex-col items-center gap-4 -mt-6">
                <svg class="w-16 h-16" viewBox="0 0 48 48" fill="#F0B90B" aria-label="Binance Logo">
                    <path d="M24 5.5L36.5 18L32.3 22.2L24 13.9L15.7 22.2L11.5 18L24 5.5Z"/>
                    <path d="M24 42.5L11.5 30L15.7 25.8L24 34.1L32.3 25.8L36.5 30L24 42.5Z"/>
                    <path d="M24 19.6L28.4 24L24 28.4L19.6 24L24 19.6Z"/>
                    <path d="M9.6 19.6L14 24L9.6 28.4L5.2 24L9.6 19.6Z"/>
                    <path d="M38.4 19.6L42.8 24L38.4 28.4L34 24L38.4 19.6Z"/>
                </svg>
                <span style="color: #F0B90B;" class="font-black text-2xl tracking-[0.14em] uppercase leading-none">
                    BINANCE
                </span>
            </div>
        </div>

        <!-- Shared Currency Dropdown Menu -->
        <div id="currencyDropdownMenu" onclick="event.stopPropagation()" class="hidden absolute z-50 w-40 rounded-2xl bg-[#262b33] border border-[#343b46] shadow-2xl py-1.5 text-sm">
            <button type="button" data-currency-option="BTC" onclick="selectCurrency('BTC')" class="currency-option w-full px-4 py-2.5 flex items-center justify-between text-left text-white hover:bg-white/5 transition cursor-pointer">
                <span class="font-semibold">BTC</span>
                <svg class="currency-check hidden w-4 h-4 text-white fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/>
                </svg>
            </button>
            <button type="button" data-currency-option="ETH" onclick="selectCurrency('ETH')" class="currency-option w-full px-4 py-2.5 flex items-center justify-between text-left text-white hover:bg-white/5 transition cursor-pointer">
                <span class="font-semibold">ETH</span>
                <svg class="currency-check hidden w-4 h-4 text-white fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/>
                </svg>
            </button>
            <button type="button" data-currency-option="BNB" onclick="selectCurrency('BNB')" class="currency-option w-full px-4 py-2.5 flex items-center justify-between text-left text-white hover:bg-white/5 transition cursor-pointer">
                <span class="font-semibold">BNB</span>
                <svg class="currency-check hidden w-4 h-4 text-white fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/>
                </svg>
            </button>
            <button type="button" data-currency-option="USDT" onclick="selectCurrency('USDT')" class="currency-option w-full px-4 py-2.5 flex items-center justify-between text-left text-white hover:bg-white/5 transition cursor-pointer">
                <span class="font-semibold">USDT</span>
                <svg class="currency-check hidden w-4 h-4 text-white fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/>
                </svg>
            </button>
            <button type="button" data-currency-option="KES" onclick="selectCurrency('KES')" class="currency-option w-full px-4 py-2.5 flex items-center justify-between text-left text-white hover:bg-white/5 transition cursor-pointer">
                <span class="font-semibold">KES</span>
                <svg class="currency-check hidden w-4 h-4 text-white fill-none stroke-current" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/>
                </svg>
            </button>
        </div>

        <!-- ==================== HOME TAB VIEW ==================== -->
        <div id="homeView" class="dash-screen-bg flex-1 flex flex-col overflow-hidden relative border-0">
            <div class="home-header-slot z-20 shrink-0 border-0">
                <div id="homeTopHeader" class="px-3 flex items-center justify-between opacity-100 translate-y-0">
                    <div class="flex items-center gap-2.5">
                        <a href="?logout=1" title="Log Out (<?php echo htmlspecialchars($user_name); ?>)" class="dash-card-bg relative w-8 h-8 rounded-full flex items-center justify-center overflow-hidden border cursor-pointer shrink-0">
                            <svg class="w-full h-full" viewBox="0 0 36 36" fill="none">
                                <defs>
                                    <radialGradient id="avatarHeadGrad" cx="45%" cy="35%" r="65%">
                                        <stop offset="0%" stop-color="#FFE866"/>
                                        <stop offset="65%" stop-color="#FCD535"/>
                                        <stop offset="100%" stop-color="#C88A04"/>
                                    </radialGradient>
                                </defs>
                                <rect width="36" height="36" rx="18" fill="#232830"/>
                                <path d="M11 34.5C11.6 30.2 14.3 28 18 28C21.7 28 24.4 30.2 25 34.5" fill="#1e2329"/>
                                <path d="M15.2 25.8H20.8V28.4C20.8 29.4 19.5 30 18 30C16.5 30 15.2 29.4 15.2 28.4V25.8Z" fill="#DFAA14"/>
                                <circle cx="10.5" cy="20.6" r="1.7" fill="#E3AE15"/>
                                <circle cx="25.5" cy="20.6" r="1.7" fill="#E3AE15"/>
                                <circle cx="10.4" cy="22.8" r="0.85" fill="#FCD535"/>
                                <circle cx="25.6" cy="22.8" r="0.85" fill="#FCD535"/>
                                <circle cx="18" cy="19.6" r="6.5" fill="url(#avatarHeadGrad)"/>
                                <path d="M10.8 16.4C10.8 11.6 14 9 18 9C22 9 25.2 11.6 25.2 16.4H10.8Z" fill="#1e2329"/>
                                <path d="M8.4 16.9C11.4 17.7 14.7 18.1 18 18.1C21.3 18.1 24.6 17.7 27.6 16.9L26.5 15.5C23.8 16.2 21 16.5 18 16.5C15 16.5 12.2 16.2 9.5 15.5L8.4 16.9Z" fill="#C97A16"/>
                                <polygon points="18,11.1 20.1,13.2 18,15.3 15.9,13.2" fill="#FCD535"/>
                                <polygon points="18,12.3 18.9,13.2 18,14.1 17.1,13.2" fill="#1e2329"/>
                            </svg>
                        </a>

                        <button type="button" onclick="showAssetToast('24/7 Customer Support · <?php echo htmlspecialchars(addslashes($user_name)); ?>')" class="text-textLight hover:text-white transition cursor-pointer">
                            <svg class="w-5 h-5 stroke-current fill-none" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M4.5 14.5V12a7.5 7.5 0 0 1 15 0v2.5"/>
                                <rect x="3" y="13.5" width="3.2" height="5.5" rx="1.6"/>
                                <path d="M17.8 13.5h1.6a1.6 1.6 0 0 1 1.6 1.6v2.2a2.2 2.2 0 0 1-2.2 2.2h-2.6"/>
                                <circle cx="15.8" cy="19.6" r="0.9" fill="currentColor" stroke="none"/>
                            </svg>
                        </button>
                    </div>

                    <div class="dash-card-bg flex items-center p-0.5 rounded-xl border">
                        <button type="button" class="dash-surface-bg px-3 py-1 text-[13px] font-bold rounded-lg text-white transition shadow-sm cursor-pointer">
                            Exchange
                        </button>
                        <button type="button" onclick="switchTab('assets')" class="px-3 py-1 text-[13px] font-medium rounded-lg text-textMuted hover:text-white transition cursor-pointer">
                            Wallet
                        </button>
                    </div>

                    <div class="flex items-center gap-3">
                        <button type="button" onclick="showAssetToast('Instant Pay')" class="text-textLight hover:text-white transition cursor-pointer">
                            <svg class="w-6 h-6 stroke-current fill-none" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <circle cx="17.2" cy="7.2" r="3.5"/>
                                <polygon points="17.2,6.0 18.4,7.2 17.2,8.4 16.0,7.2" fill="currentColor" stroke="none"/>
                                <path d="M4.2 13.8l4.4-4.2c.6-.6 1.5-.6 2.1 0 .6.6.6 1.5 0 2.1l-2.3 2.2h5.2l3.8-2.6c.7-.5 1.7-.3 2.2.4.5.7.3 1.7-.4 2.2l-4.5 3.4c-.5.4-1.2.6-1.9.6H6.2"/>
                            </svg>
                        </button>

                        <button type="button" onclick="openNotificationShade()" class="relative text-textLight hover:text-white transition cursor-pointer" aria-label="Open Phone Notification Panel">
                            <svg class="w-6 h-6 stroke-current fill-none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M4.2 5.5h15v11.5h-10l-3.5 3v-3h-1.5V5.5z"/>
                                <path d="M7.8 9.5h7.5M7.8 13h4.5"/>
                            </svg>
                            <span id="headerNotifBadge" class="<?php echo ($initial_notif_count > 0) ? '' : 'hidden'; ?> absolute -top-2 -right-3.5 bg-brandYellow text-gray-950 font-black text-[9px] px-1.5 py-0.5 rounded-full border-2 border-[#1e2329] leading-none tracking-tighter shadow-sm">
                                <?php echo $initial_notif_count; ?>
                            </span>
                        </button>
                    </div>
                </div>

                <!-- Solid Diamond -> Shrink & Separate Reload Emblem -->
                <div id="homeReloadEmblem" class="flex items-center justify-center opacity-0 pointer-events-none select-none">
                    <svg id="reloadEmblemSvg" class="reload-emblem-svg" viewBox="0 0 24 24" fill="none">
                        <rect id="reloadSolidDiamond" class="reload-solid-core" x="7.5" y="7.5" width="9" height="9" rx="1.5" fill="#FCD535"/>

                        <path id="reloadPartTop" class="reload-part reload-part-top" fill="#FCD535" d="M12 2.2L17.4 7.6L15.1 9.9L12 6.8L8.9 9.9L6.6 7.6L12 2.2Z"/>
                        <path id="reloadPartBottom" class="reload-part reload-part-bottom" fill="#FCD535" d="M12 21.8L6.6 16.4L8.9 14.1L12 17.2L15.1 14.1L17.4 16.4L12 21.8Z"/>
                        <polygon id="reloadPartLeft" class="reload-part reload-part-left" fill="#FCD535" points="4.3,9.7 6.6,12 4.3,14.3 2.0,12"/>
                        <polygon id="reloadPartRight" class="reload-part reload-part-right" fill="#FCD535" points="19.7,9.7 22.0,12 19.7,14.3 17.4,12"/>
                        <polygon id="reloadPartCenter" class="reload-part reload-part-center" fill="#FCD535" points="12,9.3 14.7,12 12,14.7 9.3,12"/>
                    </svg>
                </div>
            </div>

            <div id="homePullBody" class="flex-1 flex flex-col overflow-hidden">
                <div id="homeScrollContainer" class="scroll-panel flex-1 overflow-y-auto no-scrollbar pb-36">
                    <!-- Search Bar with Laser QR Scanner Icon -->
                    <div class="px-4 pt-3 pb-2.5">
                        <div class="dash-card-bg rounded-2xl px-3.5 py-2.5 flex items-center justify-between border cursor-pointer" onclick="showAssetToast('Search market pairs & news')">
                            <div class="flex items-center gap-2.5 text-textMuted w-full overflow-hidden">
                                <svg class="w-4 h-4 text-textMuted shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                                <div class="relative h-5 overflow-hidden w-full">
                                    <div id="searchTickerWrapper" class="ticker-transition absolute inset-0 flex items-center gap-1.5 text-xs text-textLight"></div>
                                </div>
                            </div>
                            <svg class="w-5 h-5 text-textMuted shrink-0 cursor-pointer ml-2" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 8V6a2 2 0 0 1 2-2h2M4 16v2a2 2 0 0 0 2 2h2M20 8V6a2 2 0 0 0-2-2h-2M20 16v2a2 2 0 0 1-2 2h-2"/>
                                <line x1="2" y1="12" x2="22" y2="12" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                            </svg>
                        </div>
                    </div>

                    <!-- Total Value -->
                    <div class="px-4 pt-2 pb-3">
                        <div class="flex items-center justify-between">
                            <button type="button" onclick="toggleCurrencyDropdown(event, this)" class="inline-flex items-center gap-1 text-xs text-textLight font-semibold cursor-pointer">
                                <span>Est. Total Value (<span class="active-currency-code"><?php echo htmlspecialchars($selected_currency); ?></span>)</span>
                                <svg class="w-3.5 h-3.5 text-textLight" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m19 9-7 7-7-7"/></svg>
                            </button>
                            <button type="button" onclick="showAssetToast('Add Funds selected')" class="bg-brandYellow hover:brightness-105 text-gray-950 font-bold px-4 py-1.5 rounded-xl text-xs transition shadow-md cursor-pointer">
                                Add Funds
                            </button>
                        </div>
                        <div id="homeTotalBalanceAmount" class="text-[32px] font-black tracking-tight text-white mt-1 leading-tight">
                            <?php echo number_format($usdt_balance, 2); ?>
                        </div>
                        <div id="homeApproxBalanceSub" class="text-xs text-textMuted mt-1">
                            =KSh<?php echo number_format($usdt_balance * $kes_rate, 2); ?>
                        </div>
                        <div class="flex items-center gap-2 mt-1">
                            <span class="text-xs text-textLight font-medium">Today's PNL</span>
                            <div class="flex items-center gap-1 text-xs <?php echo ($today_pnl_usdt >= 0) ? 'text-brandGreen' : 'text-brandRed'; ?> font-semibold cursor-pointer">
                                <span id="homeTodayPnlValue"><?php echo htmlspecialchars($initial_pnl_display); ?></span>
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m19 9-7 7-7-7"/></svg>
                            </div>
                        </div>
                    </div>

                    <!-- Promotional Banners -->
                    <div class="px-4 py-1.5">
                        <div id="bannerCard" class="dash-card-bg rounded-xl px-3.5 py-2.5 border relative overflow-hidden select-none touch-pan-y">
                            <div class="flex items-center justify-between">
                                <span id="bannerCategory" class="text-[11px] font-semibold text-textMuted leading-none">Trading Countdown</span>
                                <button type="button" onclick="event.stopPropagation(); showAssetToast('Banner dismissed')" class="text-textMuted hover:text-white transition cursor-pointer p-0.5 leading-none" aria-label="Dismiss banner">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
                                </button>
                            </div>

                            <div class="flex items-center justify-between gap-2.5 mt-2">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <div id="bannerIconContainer" class="w-7 h-7 rounded-full flex items-center justify-center shrink-0"></div>
                                    <h4 id="bannerTitle" class="text-xs font-bold text-white leading-snug line-clamp-2">
                                        2 Assets are listing soon
                                    </h4>
                                </div>
                                <button type="button" id="bannerBtn" onclick="event.stopPropagation(); handleBannerClick()" class="dash-surface-bg hover:brightness-110 text-white text-[11px] font-bold px-3 py-1.5 rounded-lg transition cursor-pointer shrink-0">
                                    View
                                </button>
                            </div>

                            <div id="bannerDots" class="flex justify-center items-center gap-1 mt-2">
                                <div class="w-3 h-1 bg-textLight rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Deposit Card -->
                    <div class="px-4 py-2">
                        <div onclick="showAssetToast('USD Bank Transfer (SWIFT) Deposit')" class="dash-card-bg w-full max-w-[190px] rounded-2xl p-4 border cursor-pointer">
                            <div class="flex items-center gap-2">
                                <div class="w-6 h-6 rounded-full bg-brandYellow flex items-center justify-center text-gray-950 font-black text-xs">$</div>
                                <span class="text-xs font-bold text-white">USD</span>
                            </div>
                            <div class="mt-4">
                                <span class="bg-[#183529] text-brandGreen text-[10px] font-semibold px-2 py-0.5 rounded-md">Deposit</span>
                            </div>
                            <div class="text-sm font-bold text-white mt-2 leading-snug">Bank Transfer (SWIFT)</div>
                            <div class="mt-3 text-textLight">
                                <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.7" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M5 10v7m4-7v7m6-7v7m4-7v7M2 20h20M12 3l9 5H3l9-5z"/>
                                </svg>
                            </div>
                            <div class="flex justify-center items-center gap-1.5 mt-3">
                                <div class="w-3 h-1 bg-textLight rounded-full"></div>
                                <div class="w-1 h-1 bg-[#4f5764] rounded-full"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Market Watchlist Card -->
                    <div class="px-4 py-2">
                        <div class="dash-card-bg rounded-2xl p-4 border space-y-3">
                            <div class="flex items-center justify-between text-sm font-bold">
                                <div class="flex items-center gap-4 overflow-x-auto no-scrollbar">
                                    <span id="watchTabFavorites" onclick="setWatchlistFilter('Favorites')" class="watchlist-filter-tab text-white cursor-pointer">Favorites</span>
                                    <span id="watchTabHot" onclick="setWatchlistFilter('Hot')" class="watchlist-filter-tab text-textMuted hover:text-white transition cursor-pointer">Hot</span>
                                    <span id="watchTabTradFi" onclick="setWatchlistFilter('TradFi')" class="watchlist-filter-tab text-textMuted hover:text-white transition cursor-pointer">TradFi</span>
                                    <span id="watchTabAlpha" onclick="setWatchlistFilter('Alpha')" class="watchlist-filter-tab text-textMuted hover:text-white transition cursor-pointer">Alpha</span>
                                    <span id="watchTabNew" onclick="setWatchlistFilter('New')" class="watchlist-filter-tab text-textMuted hover:text-white transition cursor-pointer">New</span>
                                </div>
                                <button type="button" onclick="showAssetToast('Watchlist menu')" class="text-textLight hover:text-white pl-2 shrink-0 cursor-pointer" aria-label="Watchlist menu">
                                    <svg class="w-4 h-4 fill-none stroke-current" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24">
                                        <path d="M4 6h16M4 12h16M4 18h16"/>
                                    </svg>
                                </button>
                            </div>

                            <div class="flex items-center justify-between text-xs font-bold">
                                <div class="flex items-center gap-4">
                                    <span id="marketModeSpot" onclick="setMarketMode('Spot')" class="text-white cursor-pointer">Spot</span>
                                    <span id="marketModeFutures" onclick="setMarketMode('Futures')" class="text-textMuted hover:text-white transition cursor-pointer">Futures</span>
                                </div>
                            </div>

                            <div class="flex items-center justify-between text-[11px] text-textMuted pt-0.5">
                                <span>Name</span>
                                <div class="flex items-center gap-5">
                                    <span>Last Price</span>
                                    <span>24h chg%</span>
                                </div>
                            </div>

                            <div id="liveWatchlistRows" class="space-y-3 pt-1"></div>

                            <div id="viewMoreSection" class="pt-2 border-t border-[#2c313a] text-center select-none">
                                <span class="text-xs font-semibold text-textMuted">View more</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Feed Strip -->
            <div style="bottom: calc(64px + var(--safe-bottom));" class="bg-[#1e2329] absolute left-0 right-0 h-10 px-4 flex items-center justify-between z-20 text-[15px] font-semibold border-0">
                <div class="flex items-center gap-5 overflow-x-auto no-scrollbar pr-2">
                    <button type="button" onclick="selectFeedStripTab('Discover', this)" class="feed-strip-btn text-white whitespace-nowrap cursor-pointer">Discover</button>
                    <button type="button" onclick="selectFeedStripTab('Following', this)" class="feed-strip-btn text-textMuted hover:text-white transition whitespace-nowrap cursor-pointer">Following</button>
                    <button type="button" onclick="selectFeedStripTab('2026BBW', this)" class="feed-strip-btn text-textMuted hover:text-white transition whitespace-nowrap cursor-pointer">2026BBW</button>
                    <button type="button" onclick="selectFeedStripTab('Stock', this)" class="feed-strip-btn text-textMuted hover:text-white transition whitespace-nowrap cursor-pointer">Stock</button>
                </div>
                <button type="button" onclick="document.getElementById('homeScrollContainer').scrollTo({ top: 0, behavior: 'smooth' })" class="text-textMuted hover:text-white transition pl-2 shrink-0 cursor-pointer" aria-label="Scroll to top">
                    <svg class="w-4 h-4 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m5 15 7-7 7 7"/>
                    </svg>
                </button>
            </div>
        </div>

        <!-- ==================== ASSETS TAB VIEW ==================== -->
        <div id="assetsView" class="dash-screen-bg hidden flex-1 flex flex-col overflow-hidden">
            <div style="padding-top: var(--header-top-pad);" class="px-4 pb-2 flex items-center justify-between shrink-0 bg-[#1e2329] z-20">
                <button type="button" onclick="selectAssetSubTab('Overview')" data-subtab="Overview" class="asset-subtab text-base font-bold text-white relative pb-1 cursor-pointer">
                    Overview
                    <span class="subtab-indicator block h-[2.5px] w-5 bg-brandYellow rounded-full mx-auto mt-1"></span>
                </button>
                <button type="button" onclick="selectAssetSubTab('Funding')" data-subtab="Funding" class="asset-subtab text-base font-medium text-textMuted hover:text-white transition pb-1 cursor-pointer">
                    Funding
                    <span class="subtab-indicator hidden h-[2.5px] w-5 bg-brandYellow rounded-full mx-auto mt-1"></span>
                </button>
                <button type="button" onclick="selectAssetSubTab('Earn')" data-subtab="Earn" class="asset-subtab text-base font-medium text-textMuted hover:text-white transition pb-1 cursor-pointer">
                    Earn
                    <span class="subtab-indicator hidden h-[2.5px] w-5 bg-brandYellow rounded-full mx-auto mt-1"></span>
                </button>
                <button type="button" onclick="selectAssetSubTab('Spot')" data-subtab="Spot" class="asset-subtab text-base font-medium text-textMuted hover:text-white transition pb-1 cursor-pointer">
                    Spot
                    <span class="subtab-indicator hidden h-[2.5px] w-5 bg-brandYellow rounded-full mx-auto mt-1"></span>
                </button>
                <button type="button" onclick="selectAssetSubTab('Futures')" data-subtab="Futures" class="asset-subtab text-base font-medium text-textMuted hover:text-white transition pb-1 cursor-pointer">
                    Futures
                    <span class="subtab-indicator hidden h-[2.5px] w-5 bg-brandYellow rounded-full mx-auto mt-1"></span>
                </button>
            </div>

            <div class="scroll-panel flex-1 overflow-y-auto no-scrollbar pb-28 px-4 pt-3 space-y-4">
                <div>
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-1.5">
                            <span class="text-xs text-textMuted font-medium">Est. Total Value</span>
                            <button type="button" onclick="toggleBalanceVisibility()" class="text-textMuted hover:text-white transition cursor-pointer" aria-label="Toggle balance visibility">
                                <svg id="assetsEyeIcon" class="w-4 h-4 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>
                        </div>

                        <button type="button" onclick="openSelectHistorySheet()" class="text-textLight hover:text-white transition p-1 cursor-pointer" aria-label="Transaction History">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.7" viewBox="0 0 24 24">
                                <rect x="4" y="4" width="16" height="16" rx="3"/>
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l2.5 1.5"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex items-baseline gap-2 mt-1">
                        <span id="totalBalanceAmount" class="text-[32px] font-bold tracking-tight text-white leading-none">
                            <?php echo number_format($usdt_balance, 2); ?>
                        </span>
                        <button type="button" onclick="toggleCurrencyDropdown(event, this)" class="inline-flex items-center gap-1 text-xs font-semibold text-textLight hover:text-white cursor-pointer">
                            <span class="active-currency-code"><?php echo htmlspecialchars($selected_currency); ?></span>
                            <svg class="w-3 h-3 fill-current text-textMuted" viewBox="0 0 20 20">
                                <path d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z"/>
                            </svg>
                        </button>
                    </div>

                    <div id="approxBalanceSub" class="text-xs text-textMuted mt-1">
                        =KSh<?php echo number_format($usdt_balance * $kes_rate, 2); ?>
                    </div>

                    <div class="flex items-center justify-between gap-3 mt-1.5">
                        <div class="flex items-center gap-1.5 text-xs min-w-0">
                            <span class="text-textMuted border-b border-dotted border-textMuted/60 shrink-0">Today's PNL</span>
                            <span id="todayPnlValue" class="<?php echo ($today_pnl_usdt >= 0) ? 'text-brandGreen' : 'text-brandRed'; ?> font-semibold truncate"><?php echo htmlspecialchars($initial_pnl_display); ?></span>
                            <svg class="w-3.5 h-3.5 text-textMuted shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6"/>
                            </svg>
                        </div>

                        <!-- Right-side PNL sparkline graph -->
                        <svg id="assetsPnlGraph" class="w-24 h-9 overflow-visible shrink-0" viewBox="0 0 96 36" fill="none" aria-label="Today's PNL Chart">
                            <defs>
                                <linearGradient id="pnlAreaGrad" x1="0" y1="0" x2="0" y2="1">
                                    <stop id="pnlGradStart" offset="0%" stop-color="<?php echo ($today_pnl_usdt >= 0) ? '#0ECB81' : '#F6465D'; ?>" stop-opacity="0.24"/>
                                    <stop id="pnlGradEnd" offset="100%" stop-color="<?php echo ($today_pnl_usdt >= 0) ? '#0ECB81' : '#F6465D'; ?>" stop-opacity="0.0"/>
                                </linearGradient>
                            </defs>
                            <path id="pnlAreaPath" d="M2,8 L6,6 L9,10 L13,7 L17,11 L20,13 L24,18 L27,14 L31,22 L34,19 L38,25 L41,22 L45,26 L48,24 L52,28 L56,26 L60,29 L64,27 L68,31 L72,29 L76,33 L80,31 L84,34 L88,32 L92,35 L95,33 L95,35 L2,35 Z" fill="url(#pnlAreaGrad)"/>
                            <polyline id="pnlLinePath" points="2,8 6,6 9,10 13,7 17,11 20,13 24,18 27,14 31,22 34,19 38,25 41,22 45,26 48,24 52,28 56,26 60,29 64,27 68,31 72,29 76,33 80,31 L84,34 L88,32 L92,35 L95,33" stroke="<?php echo ($today_pnl_usdt >= 0) ? '#0ECB81' : '#F6465D'; ?>" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>

                    <div class="flex justify-center mt-2">
                        <svg class="w-4 h-4 text-textMuted" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m19 9-7 7-7-7"/>
                        </svg>
                    </div>
                </div>

                <div class="grid grid-cols-4 gap-2 text-center pt-1">
                    <button type="button" onclick="showAssetToast('Add Funds selected')" class="flex flex-col items-center gap-2 group cursor-pointer">
                        <div class="dash-surface-bg w-12 h-12 rounded-2xl group-hover:brightness-110 flex items-center justify-center text-white transition">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m0 0-5-5m5 5 5-5"/>
                            </svg>
                        </div>
                        <span class="text-xs font-medium text-textLight">Add Funds</span>
                    </button>

                    <button type="button" onclick="showAssetToast('Send crypto selected')" class="flex flex-col items-center gap-2 group cursor-pointer">
                        <div class="dash-surface-bg w-12 h-12 rounded-2xl group-hover:brightness-110 flex items-center justify-center text-white transition">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m0 0-5 5m5-5 5 5"/>
                            </svg>
                        </div>
                        <span class="text-xs font-medium text-textLight">Send</span>
                    </button>

                    <button type="button" onclick="showAssetToast('Internal Transfer selected')" class="flex flex-col items-center gap-2 group cursor-pointer">
                        <div class="dash-surface-bg w-12 h-12 rounded-2xl group-hover:brightness-110 flex items-center justify-center text-white transition">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 8h10m0 0-3-3m3 3-3 3M17 16H7m0 0 3-3m-3 3 3 3"/>
                            </svg>
                        </div>
                        <span class="text-xs font-medium text-textLight">Transfer</span>
                    </button>

                    <button type="button" onclick="showAssetToast('Earn products selected')" class="flex flex-col items-center gap-2 group cursor-pointer">
                        <div class="dash-surface-bg w-12 h-12 rounded-2xl group-hover:brightness-110 flex items-center justify-center text-white transition">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 4h6l1 3H8l1-3z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 10a5 5 0 0 1 10 0v8a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2v-8z"/>
                                <circle cx="12" cy="14" r="1.5"/>
                            </svg>
                        </div>
                        <span class="text-xs font-medium text-textLight">Earn</span>
                    </button>
                </div>

                <!-- Allocation Card -->
                <div class="dash-card-bg rounded-2xl p-3.5 border">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-sm font-semibold text-white">Allocation</span>
                        <div class="flex items-center gap-2 text-textMuted">
                            <button type="button" onclick="showAssetToast('Allocation chart settings')" class="hover:text-white cursor-pointer" aria-label="Allocation settings">
                                <svg class="w-4 h-4 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" d="M4 7h16M4 17h16"/>
                                    <circle cx="9" cy="7" r="2" fill="#262b33"/>
                                    <circle cx="15" cy="17" r="2" fill="#262b33"/>
                                </svg>
                            </button>
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19 9-7 7-7-7"/>
                            </svg>
                        </div>
                    </div>

                    <div class="dash-surface-bg w-full h-2 rounded-full overflow-hidden flex items-center gap-0.5">
                        <div class="h-full bg-[#1677ff] rounded-l-full" style="width: 98.8%;"></div>
                        <div class="h-full bg-[#eab308] rounded-r-full" style="width: 1.2%;"></div>
                    </div>
                </div>

                <!-- Balance Card -->
                <div class="dash-card-bg rounded-2xl p-3.5 border space-y-3">
                    <div class="flex items-center justify-between">
                        <h3 class="text-base font-bold text-white">Balance</h3>
                        <button type="button" onclick="openSelectHistorySheet()" class="text-textLight hover:text-white cursor-pointer" aria-label="Balance options and history">
                            <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                                <path stroke-linecap="round" d="M4 7h16M4 12h16M4 17h16"/>
                            </svg>
                        </button>
                    </div>

                    <div onclick="openSelectHistorySheet()" class="space-y-3 cursor-pointer">
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div id="assetBalanceIcon" class="w-9 h-9 rounded-full bg-[#26A17B] flex items-center justify-center text-white shrink-0">
                                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-label="Tether USDT">
                                        <path d="M13.06 10.67v-1.7h3.22V6.62H7.72v2.35h3.22v1.7c-3.79.17-6.64.92-6.64 1.82 0 .9 2.85 1.65 6.64 1.82v6.51h2.12v-6.51c3.79-.17 6.64-.92 6.64-1.82 0-.9-2.85-1.65-6.64-1.82zm-.06 2.89c-3.28.15-5.73-.44-5.94-1.02.21-.58 2.66-1.17 5.94-1.02v2.04zm.12 0v-2.04c3.28-.15 5.73.44 5.94 1.02-.21.58-2.66 1.17-5.94 1.02z"/>
                                    </svg>
                                </div>
                                <div>
                                    <div id="assetBalanceSymbol" class="text-[15px] font-bold text-white leading-tight">USDT</div>
                                    <div id="assetBalanceName" class="text-xs text-textMuted leading-tight mt-0.5">TetherUS</div>
                                </div>
                            </div>

                            <div class="text-right">
                                <div id="usdtAssetAmount" class="text-[15px] font-bold text-white leading-tight"><?php echo number_format($usdt_balance, 0); ?></div>
                                <div id="usdtAssetSub" class="text-xs text-textMuted leading-tight mt-0.5"><?php echo number_format($usdt_balance, 0); ?> USDT</div>
                            </div>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-0.5" onclick="event.stopPropagation()">
                            <button type="button" onclick="showAssetToast('USDT Simple Earn')" class="dash-surface-bg hover:brightness-110 px-4 py-1.5 rounded-lg text-xs font-semibold text-white transition cursor-pointer">
                                Earn
                            </button>
                            <button type="button" onclick="switchTab('trade')" class="dash-surface-bg hover:brightness-110 px-4 py-1.5 rounded-lg text-xs font-semibold text-white transition cursor-pointer">
                                Trade
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== TRADE TAB VIEW ==================== -->
        <div id="tradeView" class="dash-screen-bg hidden flex-1 flex flex-col overflow-hidden">
            <div style="padding-top: var(--header-top-pad);" class="px-4 pb-2 flex items-center justify-between shrink-0 bg-[#1e2329]">
                <span id="tradePairHeader" class="text-base font-bold text-white">Spot Trade · BNB/USDT</span>
                <button type="button" onclick="switchTab('assets')" class="text-xs font-semibold text-brandYellow cursor-pointer">
                    View Assets
                </button>
            </div>
            <div class="scroll-panel flex-1 overflow-y-auto no-scrollbar pb-28 px-4 pt-4 space-y-3">
                <div class="dash-card-bg rounded-2xl p-4 border space-y-3">
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" id="tradeBuyBtn" onclick="setTradeSide('buy')" class="h-9 rounded-lg bg-brandGreen text-white text-xs font-bold transition cursor-pointer">
                            Buy
                        </button>
                        <button type="button" id="tradeSellBtn" onclick="setTradeSide('sell')" class="dash-surface-bg h-9 rounded-lg text-textMuted hover:text-white text-xs font-semibold transition cursor-pointer">
                            Sell
                        </button>
                    </div>
                    <div class="dash-surface-bg rounded-xl px-3 py-2">
                        <label class="text-[11px] text-textMuted block">Price (USDT)</label>
                        <input id="tradePriceInput" type="text" value="564.96" oninput="calculateTradeTotal()" class="w-full bg-transparent text-sm font-bold text-white focus:outline-none mt-0.5"/>
                    </div>
                    <div class="dash-surface-bg rounded-xl px-3 py-2">
                        <label class="text-[11px] text-textMuted block">Amount</label>
                        <input id="tradeAmountInput" type="text" placeholder="1.0000" oninput="calculateTradeTotal()" class="w-full bg-transparent text-sm font-bold text-white placeholder-textMuted focus:outline-none mt-0.5"/>
                    </div>
                    <div class="dash-surface-bg rounded-xl px-3 py-2">
                        <label class="text-[11px] text-textMuted block">Total (USDT)</label>
                        <input id="tradeTotalInput" type="text" placeholder="0.00" oninput="calculateTradeAmountFromTotal()" class="w-full bg-transparent text-sm font-bold text-white placeholder-textMuted focus:outline-none mt-0.5"/>
                    </div>
                    <div class="flex items-center justify-between text-xs text-textMuted">
                        <span>Est. Fee</span>
                        <span id="tradeEstFee" class="text-white font-medium">--</span>
                    </div>
                    <button type="button" id="tradeSubmitBtn" onclick="submitTradeOrder()" class="w-full h-10 rounded-xl bg-brandGreen hover:opacity-95 text-white text-sm font-bold transition cursor-pointer">
                        Buy BNB
                    </button>
                </div>
            </div>
        </div>

        <!-- ==================== SELECT HISTORY BOTTOM SHEET ==================== -->
        <div id="selectHistoryBackdrop" onclick="closeSelectHistorySheet()" class="hidden absolute inset-0 bg-black/65 z-40 transition-opacity"></div>
        <div id="selectHistorySheet" style="padding-bottom: var(--safe-bottom);" class="dash-card-bg hidden absolute left-0 right-0 bottom-0 rounded-t-3xl z-50 border-t shadow-2xl">
            <div class="flex justify-center pt-2.5 pb-1">
                <div class="w-9 h-1 rounded-full bg-gray-600/80"></div>
            </div>

            <div class="px-5 pt-2 pb-3 flex items-center justify-between">
                <h3 class="text-lg font-bold text-white">Select History</h3>
            </div>

            <div class="divide-y divide-[#2c313a] pb-5">
                <button type="button" onclick="openAssetsOverallHistory()" class="w-full px-5 py-4 flex items-center justify-between text-left hover:bg-white/5 transition cursor-pointer">
                    <div class="pr-4">
                        <div class="text-[15px] font-semibold text-white">Assets</div>
                        <div class="text-xs text-textMuted mt-1 leading-relaxed">
                            Overall, Deposit, Withdraw, P2P, Fiat Buy &amp; Sell, Convert, Earn, Transfer...
                        </div>
                    </div>
                    <svg class="w-4 h-4 text-textMuted shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6"/>
                    </svg>
                </button>

                <button type="button" onclick="showAssetToast('My Trades history selected')" class="w-full px-5 py-4 flex items-center justify-between text-left hover:bg-white/5 transition cursor-pointer">
                    <div class="pr-4">
                        <div class="text-[15px] font-semibold text-white">My Trades</div>
                        <div class="text-xs text-textMuted mt-1 leading-relaxed">
                            Spot, Cross Margin, Isolated Margin, USD®-M Futures, COIN-M Futures...
                        </div>
                    </div>
                    <svg class="w-4 h-4 text-textMuted shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6"/>
                    </svg>
                </button>
            </div>
        </div>

        <!-- ==================== ASSETS TRANSACTION HISTORY VIEW ==================== -->
        <div id="assetsHistoryView" class="dash-screen-bg hidden absolute inset-0 z-40 flex flex-col overflow-hidden">
            <div style="padding-top: var(--header-top-pad);" class="px-4 pb-2 flex items-center justify-between shrink-0">
                <button type="button" onclick="closeAssetsOverallHistory()" class="text-textLight hover:text-white p-1 -ml-1 transition cursor-pointer" aria-label="Back to Assets">
                    <svg class="w-6 h-6 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 12H5m0 0 6-6m-6 6 6 6"/>
                    </svg>
                </button>

                <div class="text-center">
                    <button type="button" onclick="showAssetToast('Filter history category: Assets')" class="inline-flex items-center gap-1.5 text-lg font-bold text-white cursor-pointer">
                        <span>Assets</span>
                        <svg class="w-3.5 h-3.5 fill-current text-textLight" viewBox="0 0 20 20">
                            <path d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z"/>
                        </svg>
                    </button>
                    <div id="historyHeaderSubLabel" class="text-xs text-textMuted leading-tight">Overall</div>
                </div>

                <button type="button" onclick="showAssetToast('Export statement')" class="text-textLight hover:text-white p-1 -mr-1 transition cursor-pointer" aria-label="Download statement">
                    <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                        <rect x="4" y="4" width="16" height="16" rx="3"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v7m0 0-3-3m3 3 3-3"/>
                    </svg>
                </button>
            </div>

            <div class="px-4 py-2.5 flex items-center justify-between shrink-0">
                <button type="button" onclick="openSelectTypeSheet()" class="inline-flex items-center gap-1.5 text-sm font-semibold text-white cursor-pointer">
                    <span id="historySelectedTypeLabel">Overall</span>
                    <svg class="w-3.5 h-3.5 fill-current text-textLight" viewBox="0 0 20 20">
                        <path d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z"/>
                    </svg>
                </button>

                <button type="button" onclick="showAssetToast('Date range: November 2026')" class="text-textLight hover:text-white transition cursor-pointer" aria-label="Filter by date">
                    <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.7" viewBox="0 0 24 24">
                        <rect x="3" y="5" width="18" height="16" rx="2"/>
                        <path stroke-linecap="round" d="M3 10h18M8 3v4M16 3v4"/>
                    </svg>
                </button>
            </div>

            <div id="assetsHistoryList" class="scroll-panel flex-1 overflow-y-auto no-scrollbar divide-y divide-[#2c313a] px-4"></div>
        </div>

        <!-- ==================== SELECT TYPE BOTTOM SHEET ==================== -->
        <div id="selectTypeBackdrop" onclick="closeSelectTypeSheet()" class="hidden absolute inset-0 bg-black/65 z-50 transition-opacity"></div>
        <div id="selectTypeSheet" style="padding-bottom: var(--safe-bottom);" class="bg-[#181c21] hidden absolute left-0 right-0 bottom-0 rounded-t-3xl z-50 border-t border-[#262b33] shadow-2xl">
            <div class="flex justify-center pt-2.5 pb-1">
                <div class="w-9 h-1 rounded-full bg-gray-600/80"></div>
            </div>
            <div class="px-5 pt-2 pb-3">
                <h3 class="text-base font-bold text-white">Select Type</h3>
            </div>
            <div id="selectTypeOptions" class="divide-y divide-[#22272e] max-h-[62vh] overflow-y-auto no-scrollbar pb-5"></div>
        </div>

        <!-- ==================== DEPOSIT DETAILS VIEW ==================== -->
        <div id="depositDetailsView" class="dash-screen-bg hidden absolute inset-0 z-50 flex flex-col overflow-hidden">
            <div style="padding-top: var(--header-top-pad);" class="px-4 pb-2 flex items-center justify-between shrink-0">
                <button type="button" onclick="closeDepositDetails()" class="text-textLight hover:text-white p-1 -ml-1 transition cursor-pointer" aria-label="Back to Deposit History">
                    <svg class="w-6 h-6 fill-none stroke-current" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 12H5m0 0 6-6m-6 6 6 6"/>
                    </svg>
                </button>
                <span class="text-lg font-bold text-white">Deposit Details</span>
                <button type="button" onclick="showAssetToast('Deposit help & FAQ')" class="text-textLight hover:text-white p-1 -mr-1 transition cursor-pointer" aria-label="Deposit help">
                    <svg class="w-5 h-5 fill-none stroke-current" stroke-width="1.8" viewBox="0 0 24 24">
                        <rect x="4.5" y="3.5" width="15" height="17" rx="2.5"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.2 9.4a2.1 2.1 0 0 1 3.7 1.3c0 1.4-1.9 1.8-1.9 3.1"/>
                        <circle cx="12" cy="16.6" r="0.95" fill="currentColor" stroke="none"/>
                    </svg>
                </button>
            </div>

            <div class="scroll-panel flex-1 overflow-y-auto no-scrollbar px-5 pt-6 pb-10">
                <div class="text-center space-y-2">
                    <div id="detailAmountTitle" class="text-[28px] font-black text-white tracking-tight">+100 USDT</div>
                    <div id="detailStatusRow" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brandGreen">
                        <span class="w-4 h-4 rounded-full bg-[#16A34A] text-[#1e2329] inline-flex items-center justify-center shrink-0">
                            <svg class="w-2.5 h-2.5 stroke-current fill-none" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M5 13l4 4L19 7"/>
                            </svg>
                        </span>
                        <span id="detailStatusText">Completed</span>
                    </div>
                    <p class="text-xs text-textMuted leading-relaxed pt-1 max-w-[290px] mx-auto">
                        Crypto has arrived in your Binance account. View your spot account balance for more details.
                    </p>
                </div>

                <div class="mt-8 space-y-4 text-sm">
                    <div class="flex items-start justify-between gap-4">
                        <span class="text-textMuted shrink-0">Network</span>
                        <span id="detailNetwork" class="text-white font-semibold text-right">TRX</span>
                    </div>

                    <div class="flex items-start justify-between gap-4">
                        <span class="text-textMuted shrink-0">Address</span>
                        <button type="button" onclick="copyDepositField('detailAddress', 'Address copied')" class="text-white font-semibold text-right inline-flex items-start justify-end gap-1.5 max-w-[230px] cursor-pointer hover:text-brandYellow transition">
                            <span id="detailAddress" class="break-all">TEUPFxejDDH5XVUsmuFRkSgP5r4so2AgNm</span>
                            <svg class="w-4 h-4 text-textMuted shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                <rect x="9" y="9" width="11" height="11" rx="2"/>
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex items-start justify-between gap-4">
                        <span class="text-textMuted shrink-0">Txid</span>
                        <button type="button" onclick="copyDepositField('detailTxid', 'Txid copied')" class="text-white font-semibold text-right inline-flex items-start justify-end gap-1.5 max-w-[230px] cursor-pointer hover:text-brandYellow transition">
                            <span id="detailTxid" class="break-all">Off-chain Transfer 402066048300</span>
                            <svg class="w-4 h-4 text-textMuted shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                <rect x="9" y="9" width="11" height="11" rx="2"/>
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex items-start justify-between gap-4">
                        <span class="text-textMuted shrink-0">Wallet</span>
                        <span id="detailWallet" class="text-white font-semibold text-right">Spot Wallet</span>
                    </div>

                    <div class="flex items-start justify-between gap-4">
                        <span class="text-textMuted shrink-0">Date</span>
                        <span id="detailDate" class="text-white font-semibold text-right">2026-08-18 16:11:42</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Floating Mascot Button -->
        <button id="floatingMascot" type="button" aria-label="Assistant Mascot" style="left: 356px; top: 720px; touch-action: none;" class="fixed sm:absolute w-12 h-12 flex items-center justify-center z-40 cursor-grab active:cursor-grabbing select-none focus:outline-none">
            <svg class="w-11 h-11 drop-shadow-[0_6px_14px_rgba(252,213,53,0.35)] pointer-events-none" viewBox="0 0 64 64" fill="none">
                <defs>
                    <radialGradient id="diamondGlow" cx="55%" cy="35%" r="65%">
                        <stop offset="0%" stop-color="#FFF59D"/>
                        <stop offset="55%" stop-color="#FCD535"/>
                        <stop offset="100%" stop-color="#F59E0B"/>
                    </radialGradient>
                </defs>
                <rect x="32" y="4" width="39.5" height="39.5" rx="9" transform="rotate(45 32 4)" fill="url(#diamondGlow)"/>
                <g class="mascot-face-group">
                    <rect x="27.2" y="25.5" width="3.4" height="6.8" rx="1.7" fill="#1e2329"/>
                    <rect x="35.8" y="25.5" width="3.4" height="6.8" rx="1.7" fill="#1e2329"/>
                    <path d="M29.2 35.2C30.4 37.3 35.6 37.3 36.8 35.2C37.1 34.7 36.7 34.2 36.1 34.2H29.9C29.3 34.2 28.9 34.7 29.2 35.2Z" fill="#1e2329"/>
                </g>
            </svg>
        </button>

        <!-- Toast Notification -->
        <div id="assetToast" style="top: calc(56px + var(--header-top-pad));" class="dash-surface-bg hidden absolute left-1/2 -translate-x-1/2 text-white text-xs font-medium px-4 py-2 rounded-full shadow-lg border border-[#454d5b] z-50 whitespace-nowrap">
            Action triggered
        </div>

        <!-- Bottom Navigation -->
        <div style="height: calc(64px + var(--safe-bottom)); padding-bottom: var(--safe-bottom);" class="dash-screen-bg absolute bottom-0 left-0 right-0 flex items-center justify-around px-2 z-30">
            <button id="navHome" type="button" onclick="switchTab('home')" class="flex flex-col items-center gap-1 text-brandYellow cursor-pointer">
                <svg id="navHomeIcon" class="w-6 h-6 fill-current" viewBox="0 0 24 24" aria-label="Home">
                    <path d="M12 2.4L17.4 7.8L14.9 10.3L12 7.4L9.1 10.3L6.6 7.8L12 2.4Z"/>
                    <path d="M5.2 9.2L8.0 12.0L5.2 14.8L2.4 12.0L5.2 9.2Z"/>
                    <path d="M12 9.2L14.8 12.0L12 14.8L9.2 12.0L12 9.2Z"/>
                    <path d="M18.8 9.2L21.6 12.0L18.8 14.8L16.0 12.0L18.8 9.2Z"/>
                    <path d="M12 21.6L6.6 16.2L9.1 13.7L12 16.6L14.9 13.7L17.4 16.2L12 21.6Z"/>
                </svg>
                <span class="text-[11px] font-medium">Home</span>
            </button>

            <button id="navMarkets" type="button" onclick="showAssetToast('Markets view')" class="flex flex-col items-center gap-1 text-textMuted hover:text-white transition relative cursor-pointer">
                <svg class="w-6 h-6 fill-none stroke-current" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <path d="M4 16l5.5-5.5 4 4 6.5-6.5"/>
                    <path d="M15 8h5v5"/>
                    <path d="M4 20h16"/>
                </svg>
                <span class="text-[11px] font-medium">Markets</span>
            </button>

            <button id="navTrade" type="button" onclick="switchTab('trade')" class="flex flex-col items-center gap-1 text-textMuted hover:text-white transition cursor-pointer">
                <svg class="w-6 h-6 fill-none stroke-current" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <path d="M7.2 7.5A7.2 7.2 0 0 1 18.4 6.7"/>
                    <path d="M18.6 4.2v3h-3"/>
                    <path d="M16.8 16.5A7.2 7.2 0 0 1 5.6 17.3"/>
                    <path d="M5.4 19.8v-3h3"/>
                    <polygon points="12,9.8 14.2,12 12,14.2 9.8,12" stroke-width="1.5" fill="none"/>
                </svg>
                <span class="text-[11px] font-medium">Trade</span>
            </button>

            <button id="navFutures" type="button" onclick="showAssetToast('Futures view')" class="flex flex-col items-center gap-1 text-textMuted hover:text-white transition relative cursor-pointer">
                <svg class="w-6 h-6 fill-none stroke-current" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <path d="M16.5 12V6.5A2.5 2.5 0 0 0 14 4H7.5A2.5 2.5 0 0 0 5 6.5v11A2.5 2.5 0 0 0 7.5 20H13"/>
                    <path d="M8.5 8.5h4.5"/>
                    <path d="M8.5 12h3"/>
                    <polygon points="17.2,14.3 19.8,16.9 17.2,19.5 14.6,16.9" stroke-width="1.6" fill="none"/>
                </svg>
                <span class="text-[11px] font-medium">Futures</span>
            </button>

            <button id="navAssets" type="button" onclick="switchTab('assets')" class="flex flex-col items-center gap-1 text-textMuted hover:text-white transition relative cursor-pointer">
                <svg class="w-6 h-6 fill-none stroke-current" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <path d="M4.5 9V6.5A2.5 2.5 0 0 1 7 4h6.5a2.5 2.5 0 0 1 2.5 2.5V8"/>
                    <rect x="3.5" y="8" width="17" height="12" rx="3"/>
                    <polygon points="15.8,11.6 18.2,14 15.8,16.4 13.4,14" stroke-width="1.7" fill="none"/>
                </svg>
                <span class="text-[11px] font-medium">Assets</span>
            </button>
        </div>

<?php endif; ?>

    </div>

<?php if ($is_logged_in): ?>
    <script>
        const NOTIFICATION_ENTRY_DELAY_MS = 10000;
        const COMPLETED_FOLLOWUP_DELAY_MS = 2500;
        const TRANSACTION_POLL_INTERVAL_MS = 30000;
        const NOTIFIED_TX_STORAGE_KEY = 'binance_notified_tx_keys_v2';
        const COMPLETED_USDT_DEPOSIT_KEYS_STORAGE_KEY = 'binance_completed_usdt_deposit_keys_v1';
        const SAVED_CURRENCY_STORAGE_KEY = 'binance_user_selected_currency';

        const PULL_REFRESH_MAX_BODY_DROP_PX = 40;
        const PULL_REFRESH_THRESHOLD_PX = 56;

        let currentUsdtBalance = Number(<?php echo json_encode($usdt_balance); ?>) || 0;
        let kesPerUsdt = Number(<?php echo json_encode($kes_rate); ?>) || 130.20;
        let profitUsdt = Number(<?php echo json_encode($today_pnl_usdt); ?>) || 0;
        let priorBaseUsdt = Number(<?php echo json_encode($prior_base_usdt); ?>) || 70.0;

        let storedCurrency = localStorage.getItem(SAVED_CURRENCY_STORAGE_KEY);
        let selectedCurrency = (storedCurrency && ['BTC', 'ETH', 'BNB', 'USDT', 'KES'].includes(storedCurrency))
            ? storedCurrency
            : (<?php echo json_encode($selected_currency); ?> || 'USDT');

        let bnbPriceUsdt = 564.41;
        let ethPriceUsdt = 1731.57;
        let btcPriceUsdt = 61764.47;

        const CURRENCY_ORDER = ['BTC', 'ETH', 'BNB', 'USDT', 'KES'];
        const USDT_ASSET_META = {
            symbol: 'USDT',
            name: 'TetherUS',
            badgeClass: 'bg-[#26A17B] text-white',
            badgeInner: `<svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-label="Tether USDT"><path d="M13.06 10.67v-1.7h3.22V6.62H7.72v2.35h3.22v1.7c-3.79.17-6.64.92-6.64 1.82 0 .9 2.85 1.65 6.64 1.82v6.51h2.12v-6.51c3.79-.17 6.64-.92 6.64-1.82 0-.9-2.85-1.65-6.64-1.82zm-.06 2.89c-3.28.15-5.73-.44-5.94-1.02.21-.58 2.66-1.17 5.94-1.02v2.04zm.12 0v-2.04c3.28-.15 5.73.44 5.94 1.02-.21.58-2.66 1.17-5.94 1.02z"/></svg>`
        };

        const NOTIFIABLE_CATEGORIES = new Set([
            'Deposit',
            'Withdraw',
            'P2P',
            'Fiat',
            'Convert',
            'Transfer',
            'Distribution',
            'Earn'
        ]);

        let balanceHidden = false;
        let toastTimer = null;
        let tradeSide = 'buy';
        let activeTradeSymbol = 'BNB';
        let isHomeRefreshing = false;
        let activeWatchlistFilter = 'Favorites';
        let activeMarketMode = 'Spot';
        let selectedHistoryType = 'Overall';
        let latestNotifiableTx = <?php echo json_encode($latest_notifiable_tx); ?>;
        let entryNotificationTimerId = null;
        let completedFollowupTimerId = null;

        function getPnlPercentStr() {
            return priorBaseUsdt !== 0 ? ((profitUsdt / priorBaseUsdt) * 100).toFixed(2) : '0.00';
        }

        function isNotifiableTransaction(tx) {
            return !!(tx && NOTIFIABLE_CATEGORIES.has(tx.category));
        }

        function getTransactionUniqueKey(tx) {
            if (!tx) return '';
            return `${tx.id ?? 0}:${tx.category ?? ''}:${tx.amount ?? ''}:${tx.date ?? ''}`;
        }

        function loadStringSetFromStorage(storageKey) {
            try {
                const raw = localStorage.getItem(storageKey);
                const arr = raw ? JSON.parse(raw) : [];
                return new Set(Array.isArray(arr) ? arr : []);
            } catch (_err) {
                return new Set();
            }
        }

        function saveStringSetToStorage(storageKey, setObj) {
            try {
                localStorage.setItem(storageKey, JSON.stringify(Array.from(setObj).slice(-120)));
            } catch (_err) {}
        }

        function hasAlreadyNotifiedTx(tx) {
            const key = getTransactionUniqueKey(tx);
            if (!key) return false;
            return loadStringSetFromStorage(NOTIFIED_TX_STORAGE_KEY).has(key);
        }

        function markTxAsNotified(tx) {
            const key = getTransactionUniqueKey(tx);
            if (!key) return;
            const set = loadStringSetFromStorage(NOTIFIED_TX_STORAGE_KEY);
            set.add(key);
            saveStringSetToStorage(NOTIFIED_TX_STORAGE_KEY, set);
        }

        function isUsdtDepositCompleted(tx) {
            if (!tx || tx.category !== 'Deposit') return false;
            const { asset } = parseTxAmountParts(tx);
            if (asset !== 'USDT') return false;
            const statusStr = String(tx.status || '').toLowerCase();
            if (statusStr.includes('complet') || statusStr.includes('success')) {
                return true;
            }
            const key = getTransactionUniqueKey(tx);
            if (!key) return false;
            return loadStringSetFromStorage(COMPLETED_USDT_DEPOSIT_KEYS_STORAGE_KEY).has(key);
        }

        function recordUsdtDepositCompleted(tx) {
            if (!tx || tx.category !== 'Deposit') return;
            const { asset } = parseTxAmountParts(tx);
            if (asset !== 'USDT') return;
            const key = getTransactionUniqueKey(tx);
            if (!key) return;
            const set = loadStringSetFromStorage(COMPLETED_USDT_DEPOSIT_KEYS_STORAGE_KEY);
            set.add(key);
            saveStringSetToStorage(COMPLETED_USDT_DEPOSIT_KEYS_STORAGE_KEY, set);
        }

        function parseTxAmountParts(tx) {
            const fallbackAsset = (tx.asset || 'USDT').toUpperCase();

            if (tx.amountValue && String(tx.amountValue).trim() !== '') {
                const cleanVal = String(tx.amountValue).replace(/[^\d.]/g, '');
                if (cleanVal !== '') {
                    return { numStr: cleanVal, asset: fallbackAsset };
                }
            }

            const raw = String(tx.amount || '').replace(/^[+-]\s*/, '').trim();
            const match = raw.match(/^([\d,]+(?:\.\d+)?)\s*([A-Za-z0-9]+)?$/);

            if (match) {
                const numOnly = match[1].replace(/,/g, '');
                const extractedAsset = (match[2] || fallbackAsset).toUpperCase();
                return { numStr: numOnly, asset: extractedAsset };
            }

            return { numStr: raw.replace(/[^\d.]/g, '') || '0', asset: fallbackAsset };
        }

        function buildProcessingNotification(tx) {
            const { numStr, asset } = parseTxAmountParts(tx);
            const actionWord = tx.category === 'Deposit' ? 'Deposit' : tx.category;
            const catLower = tx.category.toLowerCase();
            const targetAction = tx.category === 'Deposit' ? 'deposit-detail' : 'wallet-withdraw';

            return {
                id: `tx-proc-${getTransactionUniqueKey(tx)}`,
                tx,
                appName: 'Binance',
                title: `${asset} ${actionWord} Processing`,
                body: tx.category === 'Deposit'
                    ? `Your deposit of ${numStr} ${asset} is currently processing. If you do not recognize this activity, please contact support.`
                    : `Your ${catLower} of ${numStr} ${asset} is currently processing. If you do not recognize this activity, please contact support.`,
                isProcessing: true,
                targetAction
            };
        }

        function buildCompletedNotification(tx) {
            const { numStr, asset } = parseTxAmountParts(tx);
            const dateStr = tx.date || '';
            const actionWord = tx.category === 'Deposit' ? 'Deposit' : tx.category;
            const statusLabel = tx.category === 'Deposit' ? 'Successful' : 'Completed';
            const targetAction = tx.category === 'Deposit' ? 'deposit-detail' : 'wallet-withdraw';

            return {
                id: `tx-comp-${getTransactionUniqueKey(tx)}`,
                tx,
                appName: 'Binance',
                title: `${asset} ${actionWord} ${statusLabel}`,
                body: tx.category === 'Deposit'
                    ? `You have successfully deposited ${numStr} ${asset}${dateStr ? ` at ${dateStr} (UTC)` : ''}. If you do not recognize this activity, please contact support.`
                    : `Your ${actionWord.toLowerCase()} of ${numStr} ${asset} is completed${dateStr ? ` at ${dateStr} (UTC)` : ''}. If you do not recognize this activity, please contact support.`,
                isProcessing: false,
                targetAction
            };
        }

        function buildInitialShadeList(tx) {
            if (!isNotifiableTransaction(tx)) return [];
            return [
                buildProcessingNotification(tx),
                buildCompletedNotification(tx)
            ];
        }

        let savedShadeNotifications = isNotifiableTransaction(latestNotifiableTx)
            ? buildInitialShadeList(latestNotifiableTx)
            : [];

        const BINANCE_LEFT_ICON_HTML = `
            <div class="w-10 h-10 rounded-xl bg-[#1e2329] flex items-center justify-center shrink-0 shadow-sm">
                <svg class="w-6 h-6" viewBox="0 0 48 48" fill="#F0B90B" aria-label="Binance">
                    <path d="M24 5.5L36.5 18L32.3 22.2L24 13.9L15.7 22.2L11.5 18L24 5.5Z"/>
                    <path d="M24 42.5L11.5 30L15.7 25.8L24 34.1L32.3 25.8L36.5 30L24 42.5Z"/>
                    <path d="M24 19.6L28.4 24L24 28.4L19.6 24L24 19.6Z"/>
                    <path d="M9.6 19.6L14 24L9.6 28.4L5.2 24L9.6 19.6Z"/>
                    <path d="M38.4 19.6L42.8 24L38.4 28.4L34 24L38.4 19.6Z"/>
                </svg>
            </div>
        `;

        function syncSystemPermissionButton() {
            const btn = document.getElementById('shadeEnableSystemBtn');
            if (!btn) return;
            if ('Notification' in window && Notification.permission === 'default') {
                btn.classList.remove('hidden');
            } else {
                btn.classList.add('hidden');
            }
        }

        function updateShadeClock() {
            const now = new Date();
            const hh = String(now.getHours()).padStart(2, '0');
            const mm = String(now.getMinutes()).padStart(2, '0');
            const clockEl = document.getElementById('shadeClockText');
            const dateEl = document.getElementById('shadeDateText');
            if (clockEl) clockEl.textContent = `${hh}:${mm}`;
            if (dateEl) {
                dateEl.textContent = now.toLocaleDateString('en-GB', {
                    weekday: 'short',
                    day: 'numeric',
                    month: 'short'
                });
            }
        }

        function renderShadeNotifications() {
            syncSystemPermissionButton();
            const listEl = document.getElementById('shadeNotificationsList');
            const groupTitleEl = document.getElementById('shadeGroupTitle');
            const countBadge = document.getElementById('shadeSavedBadge');
            const headerBadge = document.getElementById('headerNotifBadge');

            const count = savedShadeNotifications.length;
            if (groupTitleEl) {
                groupTitleEl.textContent = count > 0 ? 'Binance' : '';
            }
            if (countBadge) countBadge.textContent = `${count} Saved`;
            if (headerBadge) {
                if (count > 0) {
                    headerBadge.textContent = String(count);
                    headerBadge.classList.remove('hidden');
                } else {
                    headerBadge.classList.add('hidden');
                }
            }

            if (!listEl) return;

            if (count === 0) {
                listEl.innerHTML = `
                    <div class="h-full flex flex-col items-center justify-center text-center py-20 text-[#4b5563]">
                        <div class="text-sm font-semibold text-[#1f2937]">No transaction notifications</div>
                        <div class="text-xs text-[#4b5563] mt-1 px-6">Processing appears after 10s, followed by Successful</div>
                    </div>
                `;
                return;
            }

            listEl.innerHTML = savedShadeNotifications.map((item) => {
                const cardBg = item.isProcessing
                    ? 'bg-gradient-to-r from-[#f5f3e7] via-[#f6f1cf] to-[#f4f4f6]'
                    : 'bg-[#f4f4f6]';

                return `
                    <div onclick="handleShadeItemClick('${item.targetAction}')" class="rounded-3xl ${cardBg} text-[#111827] px-4 py-3.5 shadow-sm border border-white/60 cursor-pointer active:scale-[0.99] transition">
                        <div class="flex items-start gap-3">
                            ${BINANCE_LEFT_ICON_HTML}
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-xs font-medium text-[#374151] leading-none">Binance</span>
                                    <svg class="w-3.5 h-3.5 text-[#374151] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m5 15 7-7 7 7"/>
                                    </svg>
                                </div>
                                <div class="text-sm font-bold text-[#111827] mt-1 leading-snug">${item.title}</div>
                                <p class="text-xs text-[#374151] mt-0.5 leading-snug line-clamp-2">
                                    ${item.body}
                                </p>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }

        function openNotificationShade() {
            updateShadeClock();
            renderShadeNotifications();
            const shade = document.getElementById('phoneNotificationShade');
            if (!shade) return;
            shade.classList.remove('shade-closed');
            shade.classList.add('shade-open');
        }

        function closeNotificationShade() {
            const shade = document.getElementById('phoneNotificationShade');
            if (!shade) return;
            shade.classList.remove('shade-open');
            shade.classList.add('shade-closed');
        }

        function clearShadeNotifications() {
            savedShadeNotifications = [];
            renderShadeNotifications();
            showAssetToast('Notifications cleared');
        }

        function navigateToTransactionWalletTarget(tx) {
            switchTab('assets');
            if (!tx) return;
            if (tx.category === 'Deposit') {
                openAssetsOverallHistory();
                selectHistoryType('Deposit');
                openDepositDetailsByRecord(tx);
            } else if (tx.category === 'Withdraw') {
                openAssetsOverallHistory();
                selectHistoryType('Withdraw');
            } else {
                openAssetsOverallHistory();
                selectHistoryType(tx.category || 'Overall');
            }
        }

        function handleShadeItemClick(actionKey) {
            closeNotificationShade();
            if (!isNotifiableTransaction(latestNotifiableTx)) {
                switchTab('assets');
                return;
            }
            if (actionKey === 'deposit-detail' && latestNotifiableTx.category === 'Deposit') {
                navigateToTransactionWalletTarget(latestNotifiableTx);
            } else if (actionKey === 'wallet-withdraw' && latestNotifiableTx.category === 'Withdraw') {
                navigateToTransactionWalletTarget(latestNotifiableTx);
            } else {
                navigateToTransactionWalletTarget(latestNotifiableTx);
            }
        }

        async function emitSingleSystemNotification(notifItem, tagName, tx) {
            if (!notifItem || !('Notification' in window) || Notification.permission !== 'granted') return;

            const options = {
                body: notifItem.body,
                icon: './binance.jpg',
                tag: tagName,
                renotify: false,
                data: {
                    category: tx ? tx.category : 'Deposit',
                    id: tx ? tx.id : 0
                }
            };

            let shownViaSw = false;
            if ('serviceWorker' in navigator) {
                try {
                    const reg = await navigator.serviceWorker.ready;
                    if (reg && typeof reg.showNotification === 'function') {
                        await reg.showNotification(notifItem.title, options);
                        shownViaSw = true;
                    }
                } catch (_err) {}
            }

            if (!shownViaSw) {
                try {
                    const n = new Notification(notifItem.title, options);
                    n.onclick = () => {
                        window.focus();
                        if (tx) navigateToTransactionWalletTarget(tx);
                        n.close();
                    };
                } catch (_err) {}
            }
        }

        function pushShadeNotification(notifItem) {
            if (!notifItem) return;
            savedShadeNotifications = [
                notifItem,
                ...savedShadeNotifications.filter((n) => n.id !== notifItem.id)
            ];
            renderShadeNotifications();
        }

        function triggerProcessingThenCompletedSequenceOnce(tx) {
            if (!isNotifiableTransaction(tx)) return;
            if (hasAlreadyNotifiedTx(tx)) return;

            markTxAsNotified(tx);

            if (completedFollowupTimerId) {
                clearTimeout(completedFollowupTimerId);
                completedFollowupTimerId = null;
            }

            const key = getTransactionUniqueKey(tx);
            const procNotif = buildProcessingNotification(tx);
            const compNotif = buildCompletedNotification(tx);

            pushShadeNotification(procNotif);
            emitSingleSystemNotification(procNotif, `binance-proc-${key}`, tx);

            completedFollowupTimerId = setTimeout(() => {
                completedFollowupTimerId = null;
                if (tx.category === 'Deposit' && parseTxAmountParts(tx).asset === 'USDT') {
                    recordUsdtDepositCompleted(tx);
                }
                pushShadeNotification(compNotif);
                emitSingleSystemNotification(compNotif, `binance-comp-${key}`, tx);
            }, COMPLETED_FOLLOWUP_DELAY_MS);
        }

        function scheduleEntryNotificationAfter10Seconds() {
            if (entryNotificationTimerId) {
                clearTimeout(entryNotificationTimerId);
                entryNotificationTimerId = null;
            }
            if (!isNotifiableTransaction(latestNotifiableTx)) return;
            if (hasAlreadyNotifiedTx(latestNotifiableTx)) return;

            entryNotificationTimerId = setTimeout(() => {
                entryNotificationTimerId = null;
                if (isNotifiableTransaction(latestNotifiableTx) && !hasAlreadyNotifiedTx(latestNotifiableTx)) {
                    triggerProcessingThenCompletedSequenceOnce(latestNotifiableTx);
                }
            }, NOTIFICATION_ENTRY_DELAY_MS);
        }

        async function handleUserGestureNotificationRequest(showToastWhenDone = false) {
            if (!('Notification' in window)) {
                if (showToastWhenDone) showAssetToast('Saved in Binance Notification Panel');
                return;
            }

            if (Notification.permission === 'default') {
                try {
                    const result = await Notification.requestPermission();
                    syncSystemPermissionButton();
                    if (result === 'granted') {
                        if (isNotifiableTransaction(latestNotifiableTx) && !hasAlreadyNotifiedTx(latestNotifiableTx)) {
                            triggerProcessingThenCompletedSequenceOnce(latestNotifiableTx);
                        }
                        if (showToastWhenDone) showAssetToast('Transaction alerts enabled');
                    } else if (showToastWhenDone) {
                        showAssetToast('Permission not granted; saved in panel');
                    }
                } catch (_err) {}
            } else if (Notification.permission === 'granted') {
                if (showToastWhenDone) showAssetToast('Transaction alerts active');
            } else if (showToastWhenDone) {
                showAssetToast('Enable in Settings > Binance');
            }
        }

        function syncLatestTransactionState(tx, triggerSequenceOnNew = false) {
            if (!isNotifiableTransaction(tx)) {
                latestNotifiableTx = null;
                savedShadeNotifications = [];
                renderShadeNotifications();
                return;
            }

            latestNotifiableTx = tx;
            renderShadeNotifications();

            if (triggerSequenceOnNew && !hasAlreadyNotifiedTx(tx)) {
                triggerProcessingThenCompletedSequenceOnce(tx);
            }
        }

        async function applyRefreshedBalanceFromServer(candidateLatestTx = null) {
            try {
                const res = await fetch(`${window.location.pathname}?api=balance&_=${Date.now()}`, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) return false;
                const payload = await res.json();
                if (!payload || !payload.ok || !payload.balance) return false;

                const txToCheck = candidateLatestTx || payload.latestTransaction || latestNotifiableTx;
                if (txToCheck && isNotifiableTransaction(txToCheck)) {
                    latestNotifiableTx = txToCheck;
                }

                if (!isUsdtDepositCompleted(txToCheck)) {
                    return false;
                }

                const b = payload.balance;
                if (Number.isFinite(Number(b.usdt_balance))) {
                    currentUsdtBalance = Number(b.usdt_balance);
                }
                if (Number.isFinite(Number(b.kes_rate)) && Number(b.kes_rate) > 0) {
                    kesPerUsdt = Number(b.kes_rate);
                }
                if (Number.isFinite(Number(b.today_pnl_usdt))) {
                    profitUsdt = Number(b.today_pnl_usdt);
                }
                if (Number.isFinite(Number(b.prior_base_usdt))) {
                    priorBaseUsdt = Number(b.prior_base_usdt);
                }

                const localCurrency = localStorage.getItem(SAVED_CURRENCY_STORAGE_KEY);
                if (localCurrency && CURRENCY_ORDER.includes(localCurrency)) {
                    selectedCurrency = localCurrency;
                } else if (b.selected_currency && CURRENCY_ORDER.includes(String(b.selected_currency))) {
                    selectedCurrency = String(b.selected_currency);
                }

                renderBalanceState();
                renderWatchlistRows();
                return true;
            } catch (_err) {
                return false;
            }
        }

        async function pollLatestTransactionFromServer() {
            try {
                const res = await fetch(`${window.location.pathname}?api=latest_transaction&_=${Date.now()}`, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) return null;
                const payload = await res.json();
                if (payload && payload.ok && payload.latestTransaction && isNotifiableTransaction(payload.latestTransaction)) {
                    const incoming = payload.latestTransaction;
                    const existsInOverall = OVERALL_HISTORY_ITEMS.some((o) => o.id === incoming.id);
                    if (!existsInOverall) {
                        OVERALL_HISTORY_ITEMS.unshift(incoming);
                        if (incoming.category === 'Deposit') {
                            DEPOSIT_HISTORY_ITEMS.unshift(incoming);
                        }
                        renderAssetsHistoryList();
                    }
                    syncLatestTransactionState(incoming, true);
                    return incoming;
                }
            } catch (_err) {}
            return null;
        }

        const HISTORY_TYPES = [
            'Overall',
            'Deposit',
            'Withdraw',
            'P2P',
            'Fiat',
            'Convert',
            'Transfer',
            'Distribution',
            'Earn'
        ];

        const OVERALL_HISTORY_ITEMS = <?php echo json_encode($overall_history); ?>;
        const DEPOSIT_HISTORY_ITEMS = <?php echo json_encode($deposit_history); ?>;

        const WATCHLIST_COINS = [
            {
                symbol: 'BNB',
                pair: 'BNB/USDT',
                name: 'BNB',
                binanceSymbol: 'BNBUSDT',
                price: 564.41,
                changePct: 0.62,
                decimals: 2,
                direction: 'up',
                badgeHtml: `<div class="w-8 h-8 rounded-full bg-brandYellow flex items-center justify-center text-gray-950 shrink-0"><svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.5l3.05 3.05-1.8 1.8L12 6.1l-1.25 1.25-1.8-1.8L12 2.5zm-5.3 5.3l1.8 1.8-1.55 1.55-1.8-1.8L6.7 7.8zm10.6 0l1.55 1.55-1.8 1.8-1.55-1.55 1.8-1.8zM12 8.9l3.1 3.1-3.1 3.1-3.1-3.1L12 8.9zm-6.85 4.25l1.55 1.55-1.8 1.8-1.55-1.55 1.8-1.8zm13.7 0l1.8 1.8-1.55 1.55-1.8-1.8 1.55-1.55zM12 16.65l1.25 1.25 1.8-1.8L12 21.5l-3.05-3.05 1.8-1.8 1.25 1.25z"/></svg></div>`
            },
            {
                symbol: 'BTC',
                pair: 'BTC/USDT',
                name: 'Bitcoin',
                binanceSymbol: 'BTCUSDT',
                price: 61764.47,
                changePct: 1.96,
                decimals: 2,
                direction: 'up',
                badgeHtml: `<div class="w-8 h-8 rounded-full bg-[#f7931a] flex items-center justify-center text-white font-black text-base shrink-0">₿</div>`
            },
            {
                symbol: 'ETH',
                pair: 'ETH/USDT',
                name: 'Ethereum',
                binanceSymbol: 'ETHUSDT',
                price: 1731.57,
                changePct: 2.48,
                decimals: 2,
                direction: 'up',
                badgeHtml: `<div class="w-8 h-8 rounded-full bg-[#3c4b7d] flex items-center justify-center text-[#a5b4fc] shrink-0"><svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor"><polygon points="12,2 5.5,12.2 12,16 18.5,12.2"/><polygon points="12,17.4 5.5,13.6 12,22 18.5,13.6" opacity="0.8"/></svg></div>`
            },
            {
                symbol: 'SOL',
                pair: 'SOL/USDT',
                name: 'Solana',
                binanceSymbol: 'SOLUSDT',
                price: 73.21,
                changePct: 3.26,
                decimals: 2,
                direction: 'up',
                badgeHtml: `<div class="w-8 h-8 rounded-full bg-gradient-to-tr from-[#9945FF] to-[#14F195] flex items-center justify-center text-gray-950 font-black text-xs shrink-0">≡</div>`
            },
            {
                symbol: 'XRP',
                pair: 'XRP/USDT',
                name: 'XRP',
                binanceSymbol: 'XRPUSDT',
                price: 0.9755,
                changePct: 2.85,
                decimals: 4,
                direction: 'up',
                badgeHtml: `<div class="w-8 h-8 rounded-full bg-[#1a1e24] border border-[#343b46] flex items-center justify-center text-white font-bold text-sm shrink-0">✕</div>`
            }
        ];

        const PROMO_BANNERS = [
            {
                category: "3rd Community Appreciation",
                title: "USD1 in Any Account: Up to 10% APR",
                btnText: "Details",
                bgIconClass: "bg-[#eab308] text-gray-950 ring-2 ring-[#ca8a04]/50",
                svgHtml: `<span class="font-extrabold text-xs">1</span>`
            },
            {
                category: "Trading Countdown",
                title: "2 Assets are listing soon",
                btnText: "View",
                bgIconClass: "bg-transparent",
                svgHtml: `<div class="flex items-center -space-x-1.5"><div class="w-5 h-5 rounded-full bg-[#f97316] flex items-center justify-center text-[8px] font-black text-white ring-1 ring-[#262b33]">m</div><div class="w-5 h-5 rounded-full bg-white text-[#15803d] flex items-center justify-center text-[8px] font-extrabold ring-1 ring-[#262b33]">KB</div></div>`
            },
            {
                category: "Trade Futures & Win",
                title: "Complete Tasks to Share 200 BNB Rewards!",
                btnText: "Join",
                bgIconClass: "bg-transparent text-white",
                svgHtml: `<svg class="w-6 h-6" viewBox="0 0 28 28" fill="none"><rect x="6" y="7" width="3" height="11" rx="0.8" fill="#9ca3af"/><line x1="7.5" y1="4" x2="7.5" y2="7" stroke="#9ca3af" stroke-width="1.4"/><line x1="7.5" y1="18" x2="7.5" y2="21" stroke="#9ca3af" stroke-width="1.4"/><rect x="13" y="5" width="3" height="8" rx="0.8" fill="#9ca3af"/><line x1="14.5" y1="3" x2="14.5" y2="5" stroke="#9ca3af" stroke-width="1.4"/><line x1="14.5" y1="13" x2="14.5" y2="15" stroke="#9ca3af" stroke-width="1.4"/><circle cx="17.5" cy="18.5" r="5" fill="#FCD535"/><circle cx="17.5" cy="18.5" r="2.2" fill="#262b33"/></svg>`
            },
            {
                category: "Invite Friends, Unlock Rewards",
                title: "You & each friend can win up to 100 USDT",
                btnText: "Join",
                bgIconClass: "bg-transparent",
                svgHtml: `<svg class="w-6 h-6" viewBox="0 0 28 28" fill="none"><path d="M5 12h18v10a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V12z" stroke="#d1d5db" stroke-width="1.6"/><rect x="12.5" y="12" width="3" height="12" fill="#FCD535"/><circle cx="14" cy="7.5" r="2.6" fill="#FCD535"/><path d="M7.5 15l1.5 1.5M20.5 15l-1.5 1.5" stroke="#FCD535" stroke-width="1.4" stroke-linecap="round"/></svg>`
            },
            {
                category: "ANT & NVDA Perps Carnival",
                title: "Trade TradFi & Share Up to 200,000 USDC",
                btnText: "Join",
                bgIconClass: "bg-[#1668dc] text-white",
                svgHtml: `<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 4v16M8.5 8.5h7M8.5 15.5h7"/></svg>`
            },
            {
                category: "November Referral Tournament",
                title: "Invite & Compete for Up to 3,000 USDC",
                btnText: "Join",
                bgIconClass: "bg-transparent",
                svgHtml: `<div class="relative w-6 h-6 flex items-center justify-center"><svg class="w-6 h-6 text-[#d1d5db]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="11" cy="12" r="7.5"/><circle cx="10.2" cy="10" r="2.2"/><path d="M6.8 15.5c1-1.5 2.5-2.2 3.4-2.2s2.4.7 3.4 2.2"/><path d="M14 10h3m-1.5-1.5v3"/></svg><span class="w-2.5 h-2.5 rounded-full bg-[#FCD535] absolute -bottom-0.5 -right-0.5"></span></div>`
            },
            {
                category: "Get Rewards",
                title: "Trade 1000 USDT bStocks on Binance Margin",
                btnText: "Go",
                bgIconClass: "bg-[#26A17B] text-white",
                svgHtml: `<svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor"><path d="M13.06 10.67v-1.7h3.22V6.62H7.72v2.35h3.22v1.7c-3.79.17-6.64.92-6.64 1.82 0 .9 2.85 1.65 6.64 1.82v6.51h2.12v-6.51c3.79-.17 6.64-.92 6.64-1.82 0-.9-2.85-1.65-6.64-1.82zm-.06 2.89c-3.28.15-5.73-.44-5.94-1.02.21-.58 2.66-1.17 5.94-1.02v2.04zm.12 0v-2.04c3.28-.15 5.73.44 5.94 1.02-.21.58-2.66 1.17-5.94 1.02z"/></svg>`
            }
        ];

        const SEARCH_TICKER_ITEMS = [
            { icon: "🎁", text: "Open Your Packs Now" },
            { icon: "🔥", text: "GM braces for post-Barra era" },
            { icon: "🏛️", text: "Citigroup sees Romanian bonds" },
            { icon: "🔥", text: "INIT is a top gainer" },
            { icon: "⚡", text: "BTC is trending now" }
        ];

        let currentBannerIdx = 0;
        let currentTickerIdx = 0;
        let bannerIntervalId = null;

        function formatNumber(num, decimals) {
            return num.toLocaleString('en-US', {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            });
        }

        function syncConversionRatesFromWatchlist() {
            const btcCoin = WATCHLIST_COINS.find((c) => c.symbol === 'BTC');
            const ethCoin = WATCHLIST_COINS.find((c) => c.symbol === 'ETH');
            const bnbCoin = WATCHLIST_COINS.find((c) => c.symbol === 'BNB');
            if (btcCoin && Number.isFinite(btcCoin.price) && btcCoin.price > 0) {
                btcPriceUsdt = btcCoin.price;
            }
            if (ethCoin && Number.isFinite(ethCoin.price) && ethCoin.price > 0) {
                ethPriceUsdt = ethCoin.price;
            }
            if (bnbCoin && Number.isFinite(bnbCoin.price) && bnbCoin.price > 0) {
                bnbPriceUsdt = bnbCoin.price;
            }
        }

        function renderWatchlistRows(flashedSymbol = null) {
            const container = document.getElementById('liveWatchlistRows');
            if (!container) return;

            const multiplier = activeMarketMode === 'Futures' ? 1.0012 : 1;

            container.innerHTML = WATCHLIST_COINS.map((coin) => {
                const displayPrice = coin.price * multiplier;
                const kesPrice = displayPrice * kesPerUsdt;
                const isPositive = coin.changePct >= 0;
                const pctText = `${isPositive ? '+' : ''}${coin.changePct.toFixed(2)}%`;
                const pillClass = isPositive ? 'bg-brandGreen text-white' : 'bg-brandRed text-white';
                const flashClass = flashedSymbol === coin.symbol
                    ? (coin.direction === 'down' ? 'price-flash-down' : 'price-flash-up')
                    : '';

                return `
                    <div onclick="openPairInTrade('${coin.symbol}', ${displayPrice.toFixed(coin.decimals)})" class="flex items-center justify-between cursor-pointer py-0.5 hover:bg-white/[0.02] rounded-xl transition">
                        <div class="flex items-center gap-2.5">
                            ${coin.badgeHtml}
                            <div>
                                <div class="text-sm font-bold text-white leading-tight">${coin.symbol} <span class="text-xs font-medium text-textMuted">/USDT</span></div>
                                <div class="text-xs text-textMuted leading-tight mt-0.5">${coin.name}</div>
                            </div>
                        </div>

                        <div class="text-right flex items-center gap-3.5">
                            <div class="text-right">
                                <div class="text-sm font-bold text-white leading-tight ${flashClass}">${formatNumber(displayPrice, coin.decimals)}</div>
                                <div class="text-[11px] text-textMuted leading-tight mt-0.5">KSh${formatNumber(kesPrice, 2)}</div>
                            </div>
                            <span class="${pillClass} text-xs font-bold px-2.5 py-2 rounded-lg min-w-[68px] text-center">${pctText}</span>
                        </div>
                    </div>
                `;
            }).join('');
        }

        function setWatchlistFilter(tabName) {
            activeWatchlistFilter = tabName;
            document.querySelectorAll('.watchlist-filter-tab').forEach((el) => {
                if (el.textContent.trim() === tabName) {
                    el.classList.remove('text-textMuted');
                    el.classList.add('text-white');
                } else {
                    el.classList.remove('text-white');
                    el.classList.add('text-textMuted');
                }
            });
            showAssetToast(`${tabName} watchlist`);
        }

        function setMarketMode(mode) {
            activeMarketMode = mode;
            const spotEl = document.getElementById('marketModeSpot');
            const futEl = document.getElementById('marketModeFutures');
            if (spotEl && futEl) {
                if (mode === 'Spot') {
                    spotEl.className = 'text-white cursor-pointer';
                    futEl.className = 'text-textMuted hover:text-white transition cursor-pointer';
                } else {
                    futEl.className = 'text-white cursor-pointer';
                    spotEl.className = 'text-textMuted hover:text-white transition cursor-pointer';
                }
            }
            renderWatchlistRows();
        }

        function openPairInTrade(symbol, priceVal) {
            activeTradeSymbol = symbol;
            const header = document.getElementById('tradePairHeader');
            const priceInput = document.getElementById('tradePriceInput');
            const submitBtn = document.getElementById('tradeSubmitBtn');
            if (header) header.textContent = `${activeMarketMode} Trade · ${symbol}/USDT`;
            if (priceInput) priceInput.value = String(priceVal);
            if (submitBtn) submitBtn.textContent = `${tradeSide === 'buy' ? 'Buy' : 'Sell'} ${symbol}`;
            switchTab('trade');
        }

        function applyMicroPriceTick() {
            let flashed = null;
            WATCHLIST_COINS.forEach((coin, idx) => {
                const swing = (Math.random() - 0.48) * (coin.price * 0.00065);
                const nextPrice = Math.max(0.0001, coin.price + swing);
                coin.direction = nextPrice >= coin.price ? 'up' : 'down';
                coin.price = nextPrice;
                coin.changePct = Number((coin.changePct + (Math.random() - 0.48) * 0.04).toFixed(2));
                if (idx === (Math.floor(Date.now() / 3000) % WATCHLIST_COINS.length)) {
                    flashed = coin.symbol;
                }
            });
            syncConversionRatesFromWatchlist();
            renderWatchlistRows(flashed);
            if (selectedCurrency === 'BTC' || selectedCurrency === 'ETH' || selectedCurrency === 'BNB') {
                renderBalanceState();
            }
        }

        async function fetchLiveMarketTickers() {
            const symbolsParam = encodeURIComponent(JSON.stringify(WATCHLIST_COINS.map((c) => c.binanceSymbol)));
            const endpoint = `https://data-api.binance.vision/api/v3/ticker/24hr?symbols=${symbolsParam}`;

            try {
                const res = await fetch(endpoint, { cache: 'no-store' });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (!Array.isArray(data)) throw new Error('Invalid ticker payload');

                const mapBySymbol = new Map(data.map((item) => [item.symbol, item]));
                let changedSymbol = null;

                WATCHLIST_COINS.forEach((coin) => {
                    const live = mapBySymbol.get(coin.binanceSymbol);
                    if (live && live.lastPrice) {
                        const parsedPrice = parseFloat(live.lastPrice);
                        const parsedPct = parseFloat(live.priceChangePercent);
                        if (Number.isFinite(parsedPrice)) {
                            if (Math.abs(parsedPrice - coin.price) > 1e-8) {
                                coin.direction = parsedPrice >= coin.price ? 'up' : 'down';
                                changedSymbol = coin.symbol;
                            }
                            coin.price = parsedPrice;
                        }
                        if (Number.isFinite(parsedPct)) {
                            coin.changePct = parsedPct;
                        }
                    }
                });

                syncConversionRatesFromWatchlist();
                renderWatchlistRows(changedSymbol);
                renderBalanceState();
            } catch (_err) {
                applyMicroPriceTick();
            }
        }

        function selectFeedStripTab(label, el) {
            document.querySelectorAll('.feed-strip-btn').forEach((btn) => {
                btn.classList.remove('text-white');
                btn.classList.add('text-textMuted');
            });
            if (el) {
                el.classList.remove('text-textMuted');
                el.classList.add('text-white');
            }
            showAssetToast(`${label} feed`);
        }

        function updatePromoBanner() {
            const banner = PROMO_BANNERS[currentBannerIdx];
            const catEl = document.getElementById('bannerCategory');
            const iconEl = document.getElementById('bannerIconContainer');
            const titleEl = document.getElementById('bannerTitle');
            const btnEl = document.getElementById('bannerBtn');
            const dotsContainer = document.getElementById('bannerDots');

            if (catEl) catEl.textContent = banner.category;
            if (iconEl) {
                iconEl.className = `w-7 h-7 rounded-full flex items-center justify-center shrink-0 ${banner.bgIconClass}`;
                iconEl.innerHTML = banner.svgHtml;
            }
            if (titleEl) titleEl.textContent = banner.title;
            if (btnEl) btnEl.textContent = banner.btnText;

            if (dotsContainer) {
                dotsContainer.innerHTML = PROMO_BANNERS.map((_, idx) => {
                    return idx === currentBannerIdx
                        ? `<div class="w-3 h-1 bg-textLight rounded-full transition-all duration-300"></div>`
                        : `<div class="w-1 h-1 bg-[#4f5764] rounded-full transition-all duration-300"></div>`;
                }).join('');
            }
        }

        function goToBanner(nextIdx, restartTimer = false) {
            const total = PROMO_BANNERS.length;
            currentBannerIdx = ((nextIdx % total) + total) % total;
            updatePromoBanner();
            if (restartTimer) {
                startBannerRotation();
            }
        }

        function handleBannerClick() {
            const banner = PROMO_BANNERS[currentBannerIdx];
            showAssetToast(`${banner.category} clicked`);
        }

        function startBannerRotation() {
            if (bannerIntervalId) {
                clearInterval(bannerIntervalId);
            }
            updatePromoBanner();
            bannerIntervalId = setInterval(() => {
                currentBannerIdx = (currentBannerIdx + 1) % PROMO_BANNERS.length;
                updatePromoBanner();
            }, 8000);
        }

        function initBannerSwipeScroll() {
            const card = document.getElementById('bannerCard');
            if (!card) return;

            let startX = 0;
            let startY = 0;
            let isSwiping = false;

            card.addEventListener('pointerdown', (e) => {
                startX = e.clientX;
                startY = e.clientY;
                isSwiping = true;
            });

            card.addEventListener('pointerup', (e) => {
                if (!isSwiping) return;
                isSwiping = false;
                const dx = e.clientX - startX;
                const dy = e.clientY - startY;

                if (Math.abs(dx) > 28 && Math.abs(dx) > Math.abs(dy)) {
                    if (dx < 0) {
                        goToBanner(currentBannerIdx + 1, true);
                    } else {
                        goToBanner(currentBannerIdx - 1, true);
                    }
                }
            });

            card.addEventListener('pointercancel', () => {
                isSwiping = false;
            });

            card.addEventListener('wheel', (e) => {
                if (Math.abs(e.deltaX) > 15) {
                    e.preventDefault();
                    if (e.deltaX > 0) {
                        goToBanner(currentBannerIdx + 1, true);
                    } else {
                        goToBanner(currentBannerIdx - 1, true);
                    }
                }
            }, { passive: false });
        }

        function updateSearchTicker() {
            const wrapper = document.getElementById('searchTickerWrapper');
            if (!wrapper) return;
            const item = SEARCH_TICKER_ITEMS[currentTickerIdx];
            wrapper.style.opacity = '0';
            wrapper.style.transform = 'translateY(-8px)';
            setTimeout(() => {
                wrapper.innerHTML = `<span class="shrink-0">${item.icon}</span><span class="font-medium text-gray-300 truncate">${item.text}</span>`;
                wrapper.style.opacity = '1';
                wrapper.style.transform = 'translateY(0)';
            }, 200);
        }

        function startSearchTickerRotation() {
            updateSearchTicker();
            setInterval(() => {
                currentTickerIdx = (currentTickerIdx + 1) % SEARCH_TICKER_ITEMS.length;
                updateSearchTicker();
            }, 5000);
        }

        function convertUsdt(usdtValue, currencyCode) {
            if (currencyCode === 'KES') {
                return usdtValue * kesPerUsdt;
            }
            if (currencyCode === 'BNB') {
                return usdtValue / bnbPriceUsdt;
            }
            if (currencyCode === 'ETH') {
                return usdtValue / ethPriceUsdt;
            }
            if (currencyCode === 'BTC') {
                return usdtValue / btcPriceUsdt;
            }
            return usdtValue;
        }

        function formatBalanceNumber(usdtValue, currencyCode) {
            const converted = convertUsdt(usdtValue, currencyCode);
            if (currencyCode === 'KES') {
                return formatNumber(converted, 2);
            }
            if (currencyCode === 'BNB') {
                return formatNumber(converted, 6);
            }
            if (currencyCode === 'ETH') {
                return formatNumber(converted, 8);
            }
            if (currencyCode === 'BTC') {
                return formatNumber(converted, 8);
            }
            return formatNumber(converted, 2);
        }

        function formatSecondAssetPrice(usdtValue, currencyCode) {
            if (currencyCode === 'KES') {
                return `KSh${formatNumber(convertUsdt(usdtValue, 'KES'), 2)}`;
            }
            if (currencyCode === 'BNB') {
                return `${formatNumber(convertUsdt(usdtValue, 'BNB'), 6)} BNB`;
            }
            if (currencyCode === 'ETH') {
                return `${formatNumber(convertUsdt(usdtValue, 'ETH'), 8)} ETH`;
            }
            if (currencyCode === 'BTC') {
                return `${formatNumber(convertUsdt(usdtValue, 'BTC'), 8)} BTC`;
            }
            return `${formatNumber(usdtValue, 0)} USDT`;
        }

        function formatPnlString(currencyCode) {
            const profitConverted = convertUsdt(profitUsdt, currencyCode);
            const pctStr = getPnlPercentStr();
            const isNegative = profitConverted < 0;
            const sign = isNegative ? '-' : '+';
            const absProfit = Math.abs(profitConverted);

            if (currencyCode === 'KES') {
                return `${sign}KSh${absProfit.toFixed(2)} (${pctStr}%)`;
            }
            if (currencyCode === 'BNB') {
                return `${sign}${absProfit.toFixed(8)} BNB (${pctStr}%)`;
            }
            if (currencyCode === 'ETH') {
                return `${sign}${absProfit.toFixed(8)} ETH (${pctStr}%)`;
            }
            if (currencyCode === 'BTC') {
                return `${sign}${absProfit.toFixed(8)} BTC (${pctStr}%)`;
            }
            return `${sign}${absProfit.toFixed(8)} USDT (${pctStr}%)`;
        }

        function updateAssetsPnlGraphColor() {
            const isPos = profitUsdt >= 0;
            const color = isPos ? '#0ECB81' : '#F6465D';
            const gradStart = document.getElementById('pnlGradStart');
            const gradEnd = document.getElementById('pnlGradEnd');
            const linePath = document.getElementById('pnlLinePath');
            if (gradStart) gradStart.setAttribute('stop-color', color);
            if (gradEnd) gradEnd.setAttribute('stop-color', color);
            if (linePath) linePath.setAttribute('stroke', color);
        }

        function updateDropdownCheckmarks() {
            const menu = document.getElementById('currencyDropdownMenu');
            if (menu) {
                CURRENCY_ORDER.forEach((code) => {
                    const btn = menu.querySelector(`[data-currency-option="${code}"]`);
                    if (btn) menu.appendChild(btn);
                });
            }
            document.querySelectorAll('.currency-option').forEach((btn) => {
                const code = btn.getAttribute('data-currency-option');
                const check = btn.querySelector('.currency-check');
                if (code === selectedCurrency) {
                    btn.classList.add('text-white');
                    if (check) check.classList.remove('hidden');
                } else {
                    if (check) check.classList.add('hidden');
                }
            });
        }

        function toggleCurrencyDropdown(event, triggerEl) {
            event.stopPropagation();
            const menu = document.getElementById('currencyDropdownMenu');
            const frame = document.getElementById('mobileFrame');
            if (!menu || !frame || !triggerEl) return;

            const isHidden = menu.classList.contains('hidden');
            if (!isHidden) {
                menu.classList.add('hidden');
                return;
            }

            updateDropdownCheckmarks();
            menu.classList.remove('hidden');

            const frameRect = frame.getBoundingClientRect();
            const btnRect = triggerEl.getBoundingClientRect();
            const menuWidth = menu.offsetWidth || 160;

            let left = btnRect.left - frameRect.left + (btnRect.width / 2) - (menuWidth / 2);
            left = Math.max(12, Math.min(frameRect.width - menuWidth - 12, left));
            const top = Math.min(frameRect.height - 230, btnRect.bottom - frameRect.top + 8);

            menu.style.left = `${left}px`;
            menu.style.top = `${top}px`;
        }

        function selectCurrency(code) {
            selectedCurrency = CURRENCY_ORDER.includes(code) ? code : 'USDT';

            try {
                localStorage.setItem(SAVED_CURRENCY_STORAGE_KEY, selectedCurrency);
            } catch (_e) {}

            fetch(`${window.location.pathname}?api=update_currency&currency=${encodeURIComponent(selectedCurrency)}`)
                .catch(() => {});

            const menu = document.getElementById('currencyDropdownMenu');
            if (menu) menu.classList.add('hidden');
            renderBalanceState();
        }

        function handleGlobalClick() {
            const menu = document.getElementById('currencyDropdownMenu');
            if (menu && !menu.classList.contains('hidden')) {
                menu.classList.add('hidden');
            }
        }

        function syncMascotVisibility() {
            const mascot = document.getElementById('floatingMascot');
            if (!mascot) return;
            const historyView = document.getElementById('assetsHistoryView');
            const detailsView = document.getElementById('depositDetailsView');
            const isInHistoryOrReceipt =
                (historyView && !historyView.classList.contains('hidden')) ||
                (detailsView && !detailsView.classList.contains('hidden'));

            if (isInHistoryOrReceipt) {
                mascot.classList.add('hidden');
            } else {
                mascot.classList.remove('hidden');
            }
        }

        function setHomeScrollLocked(locked) {
            const scrollContainer = document.getElementById('homeScrollContainer');
            if (!scrollContainer) return;
            if (locked) {
                scrollContainer.scrollTop = 0;
                scrollContainer.classList.add('scroll-locked');
            } else {
                scrollContainer.classList.remove('scroll-locked');
            }
        }

        function setHomePullDragging(dragging) {
            const homeView = document.getElementById('homeView');
            if (!homeView) return;
            if (dragging) {
                homeView.classList.add('pull-dragging');
            } else {
                homeView.classList.remove('pull-dragging');
            }
        }

        function setHomeTopHeaderReloadMode(isReload) {
            const topHeader = document.getElementById('homeTopHeader');
            const emblemBar = document.getElementById('homeReloadEmblem');
            if (!topHeader || !emblemBar) return;

            if (isReload) {
                topHeader.style.opacity = '0';
                topHeader.style.transform = 'translate3d(0, -8px, 0)';
                topHeader.style.pointerEvents = 'none';
            } else {
                emblemBar.style.opacity = '0';
                emblemBar.style.transform = 'translate3d(0, -2px, 0)';

                topHeader.style.opacity = '1';
                topHeader.style.transform = 'translate3d(0, 0, 0)';
                topHeader.style.pointerEvents = 'auto';
            }
        }

        function applyEmblemPullTransform(progress) {
            const clamped = Math.max(0, Math.min(1, progress));
            const topHeader = document.getElementById('homeTopHeader');
            const pullBody = document.getElementById('homePullBody');
            const emblemBar = document.getElementById('homeReloadEmblem');

            const solidDiamond = document.getElementById('reloadSolidDiamond');
            const partTop = document.getElementById('reloadPartTop');
            const partBottom = document.getElementById('reloadPartBottom');
            const partLeft = document.getElementById('reloadPartLeft');
            const partRight = document.getElementById('reloadPartRight');
            const partCenter = document.getElementById('reloadPartCenter');

            if (topHeader) {
                const headerDrop = (clamped * 6).toFixed(2);
                const headerOpacity = Math.max(0, 1 - clamped * 1.5).toFixed(2);
                topHeader.style.transform = `translate3d(0, ${headerDrop}px, 0)`;
                topHeader.style.opacity = headerOpacity;
            }

            if (pullBody) {
                const bodyDrop = (clamped * PULL_REFRESH_MAX_BODY_DROP_PX).toFixed(2);
                pullBody.style.transform = `translate3d(0, ${bodyDrop}px, 0)`;
            }

            if (emblemBar) {
                const opacity = Math.min(1, clamped * 1.4).toFixed(2);
                emblemBar.style.opacity = opacity;
                emblemBar.style.transform = `translate3d(0, 0px, 0)`;
            }

            const shrinkRatio = Math.min(1, clamped / 0.65);
            const splitRatio = Math.max(0, (clamped - 0.55) / 0.45);

            if (solidDiamond) {
                const solidScale = (0.95 - shrinkRatio * 0.39).toFixed(3);
                const solidOpacity = (1 - splitRatio * 0.9).toFixed(2);
                solidDiamond.style.transform = `rotate(45deg) scale(${solidScale})`;
                solidDiamond.style.opacity = solidOpacity;
            }

            if (partTop) {
                partTop.style.transform = `translate3d(0px, ${(2 - splitRatio * 5.5).toFixed(2)}px, 0) scale(${(0.58 + splitRatio * 0.37).toFixed(2)})`;
                partTop.style.opacity = `${(splitRatio).toFixed(2)}`;
            }
            if (partBottom) {
                partBottom.style.transform = `translate3d(0px, ${(-2 + splitRatio * 5).toFixed(2)}px, 0) scale(${(0.58 + splitRatio * 0.34).toFixed(2)})`;
                partBottom.style.opacity = `${(splitRatio).toFixed(2)}`;
            }
            if (partLeft) {
                partLeft.style.transform = `translate3d(${(2 - splitRatio * 6).toFixed(2)}px, 0px, 0) scale(${(0.58 + splitRatio * 0.37).toFixed(2)})`;
                partLeft.style.opacity = `${(splitRatio).toFixed(2)}`;
            }
            if (partRight) {
                partRight.style.transform = `translate3d(${(-2 + splitRatio * 6).toFixed(2)}px, 0px, 0) scale(${(0.58 + splitRatio * 0.37).toFixed(2)})`;
                partRight.style.opacity = `${(splitRatio).toFixed(2)}`;
            }
            if (partCenter) {
                partCenter.style.transform = `scale(${(0.58 + splitRatio * 0.37).toFixed(2)})`;
                partCenter.style.opacity = `${(splitRatio).toFixed(2)}`;
            }
        }

        function resetEmblemPullTransform() {
            const pullBody = document.getElementById('homePullBody');
            const emblemBar = document.getElementById('homeReloadEmblem');
            const parts = document.querySelectorAll('#reloadEmblemSvg .reload-part');
            const solidDiamond = document.getElementById('reloadSolidDiamond');

            if (pullBody) {
                pullBody.style.transform = 'translate3d(0, 0px, 0)';
            }
            if (emblemBar) {
                emblemBar.style.opacity = '0';
                emblemBar.style.transform = 'translate3d(0, 0px, 0)';
            }
            parts.forEach((el) => {
                el.style.transform = '';
                el.style.opacity = '';
            });
            if (solidDiamond) {
                solidDiamond.style.transform = '';
                solidDiamond.style.opacity = '';
            }
        }

        function triggerHomeReload() {
            try {
                const emblem = document.getElementById('homeReloadEmblem');
                if (!emblem) return;

                setHomePullDragging(false);
                resetEmblemPullTransform();
                isHomeRefreshing = true;
                setHomeScrollLocked(true);
                setHomeTopHeaderReloadMode(true);
                emblem.style.opacity = '1';
                emblem.style.transform = 'translate3d(0, 0px, 0)';
                emblem.classList.add('emblem-morphing');

                Promise.all([
                    applyRefreshedBalanceFromServer(latestNotifiableTx),
                    fetchLiveMarketTickers()
                ]).finally(() => {
                    setTimeout(() => {
                        emblem.classList.remove('emblem-morphing');
                        resetEmblemPullTransform();
                        isHomeRefreshing = false;
                        setHomeScrollLocked(false);
                        setHomeTopHeaderReloadMode(false);
                    }, 1650);
                });
            } catch (err) {
                console.error('Error during Home reload animation:', err);
                setHomePullDragging(false);
                isHomeRefreshing = false;
                setHomeScrollLocked(false);
                resetEmblemPullTransform();
                setHomeTopHeaderReloadMode(false);
            }
        }

        function initHomePullToRefresh() {
            try {
                const scrollContainer = document.getElementById('homeScrollContainer');
                const emblem = document.getElementById('homeReloadEmblem');
                if (!scrollContainer || !emblem) return;

                let touchStartY = 0;
                let isPulling = false;
                let pullDistance = 0;
                let rafId = null;

                scrollContainer.addEventListener('touchstart', (e) => {
                    if (isHomeRefreshing) {
                        scrollContainer.scrollTop = 0;
                        isPulling = false;
                        return;
                    }
                    if (!e.touches || !e.touches.length) return;
                    if (scrollContainer.scrollTop <= 0) {
                        touchStartY = e.touches[0].clientY;
                        isPulling = true;
                        pullDistance = 0;
                    } else {
                        isPulling = false;
                    }
                }, { passive: true });

                scrollContainer.addEventListener('touchmove', (e) => {
                    if (isHomeRefreshing) {
                        scrollContainer.scrollTop = 0;
                        return;
                    }
                    if (!isPulling || !e.touches || !e.touches.length) return;
                    const deltaY = e.touches[0].clientY - touchStartY;

                    if (deltaY > 0 && scrollContainer.scrollTop <= 0) {
                        pullDistance = deltaY;
                        setHomePullDragging(true);
                        if (!rafId) {
                            rafId = requestAnimationFrame(() => {
                                rafId = null;
                                if (!isPulling || isHomeRefreshing) return;
                                setHomeTopHeaderReloadMode(true);
                                applyEmblemPullTransform(pullDistance / PULL_REFRESH_THRESHOLD_PX);
                            });
                        }
                    } else if (deltaY < -4) {
                        isPulling = false;
                        setHomePullDragging(false);
                        if (rafId) {
                            cancelAnimationFrame(rafId);
                            rafId = null;
                        }
                        resetEmblemPullTransform();
                        setHomeTopHeaderReloadMode(false);
                    }
                }, { passive: true });

                const finishHomePull = () => {
                    if (!isPulling) return;
                    isPulling = false;
                    setHomePullDragging(false);
                    if (rafId) {
                        cancelAnimationFrame(rafId);
                        rafId = null;
                    }

                    if (!isHomeRefreshing && pullDistance >= PULL_REFRESH_THRESHOLD_PX) {
                        triggerHomeReload();
                    } else if (!isHomeRefreshing) {
                        resetEmblemPullTransform();
                        setHomeTopHeaderReloadMode(false);
                    }
                    pullDistance = 0;
                };

                scrollContainer.addEventListener('touchend', finishHomePull);
                scrollContainer.addEventListener('touchcancel', finishHomePull);
            } catch (err) {
                console.error('Error initializing Home pull-to-refresh:', err);
            }
        }

        function switchTab(tabName) {
            try {
                const homeView = document.getElementById('homeView');
                const tradeView = document.getElementById('tradeView');
                const assetsView = document.getElementById('assetsView');
                const navHome = document.getElementById('navHome');
                const navTrade = document.getElementById('navTrade');
                const navAssets = document.getElementById('navAssets');

                if (!homeView || !tradeView || !assetsView || !navHome || !navTrade || !navAssets) return;

                homeView.classList.add('hidden');
                tradeView.classList.add('hidden');
                assetsView.classList.add('hidden');

                navHome.classList.remove('text-brandYellow');
                navHome.classList.add('text-textMuted');
                navTrade.classList.remove('text-brandYellow');
                navTrade.classList.add('text-textMuted');
                navAssets.classList.remove('text-brandYellow');
                navAssets.classList.add('text-textMuted');

                if (tabName === 'assets') {
                    assetsView.classList.remove('hidden');
                    navAssets.classList.remove('text-textMuted');
                    navAssets.classList.add('text-brandYellow');
                    updateAssetsPnlGraphColor();
                } else if (tabName === 'trade') {
                    tradeView.classList.remove('hidden');
                    navTrade.classList.remove('text-textMuted');
                    navTrade.classList.add('text-brandYellow');
                } else {
                    homeView.classList.remove('hidden');
                    navHome.classList.remove('text-textMuted');
                    navHome.classList.add('text-brandYellow');
                }
                syncMascotVisibility();
            } catch (err) {
                console.error('Error switching tab:', err);
            }
        }

        function setTradeSide(side) {
            try {
                tradeSide = side;
                const buyBtn = document.getElementById('tradeBuyBtn');
                const sellBtn = document.getElementById('tradeSellBtn');
                const submitBtn = document.getElementById('tradeSubmitBtn');

                if (!buyBtn || !sellBtn || !submitBtn) return;

                if (side === 'buy') {
                    buyBtn.className = 'h-9 rounded-lg bg-brandGreen text-white text-xs font-bold transition cursor-pointer';
                    sellBtn.className = 'dash-surface-bg h-9 rounded-lg text-textMuted hover:text-white text-xs font-semibold transition cursor-pointer';
                    submitBtn.className = 'w-full h-10 rounded-xl bg-brandGreen hover:opacity-95 text-white text-sm font-bold transition cursor-pointer';
                    submitBtn.textContent = `Buy ${activeTradeSymbol}`;
                } else {
                    sellBtn.className = 'h-9 rounded-lg bg-brandRed text-white text-xs font-bold transition cursor-pointer';
                    buyBtn.className = 'dash-surface-bg h-9 rounded-lg text-textMuted hover:text-white text-xs font-semibold transition cursor-pointer';
                    submitBtn.className = 'w-full h-10 rounded-xl bg-brandRed hover:opacity-95 text-white text-sm font-bold transition cursor-pointer';
                    submitBtn.textContent = `Sell ${activeTradeSymbol}`;
                }
            } catch (err) {
                console.error('Error setting trade side:', err);
            }
        }

        function parseTradeNumber(val) {
            const cleaned = String(val || '').replace(/,/g, '').trim();
            const num = parseFloat(cleaned);
            return Number.isFinite(num) ? num : 0;
        }

        function calculateTradeTotal() {
            const priceInput = document.getElementById('tradePriceInput');
            const amountInput = document.getElementById('tradeAmountInput');
            const totalInput = document.getElementById('tradeTotalInput');
            const estFeeEl = document.getElementById('tradeEstFee');

            if (!priceInput || !amountInput || !totalInput) return;

            const price = parseTradeNumber(priceInput.value);
            const amount = parseTradeNumber(amountInput.value);

            if (amount > 0 && price > 0) {
                const total = price * amount;
                totalInput.value = total.toFixed(2);
                if (estFeeEl) {
                    estFeeEl.textContent = `${(amount * 0.001).toFixed(6)} ${activeTradeSymbol}`;
                }
            } else if (!amountInput.value.trim()) {
                totalInput.value = '';
                if (estFeeEl) estFeeEl.textContent = '--';
            }
        }

        function calculateTradeAmountFromTotal() {
            const priceInput = document.getElementById('tradePriceInput');
            const amountInput = document.getElementById('tradeAmountInput');
            const totalInput = document.getElementById('tradeTotalInput');
            const estFeeEl = document.getElementById('tradeEstFee');

            if (!priceInput || !amountInput || !totalInput) return;

            const price = parseTradeNumber(priceInput.value);
            const total = parseTradeNumber(totalInput.value);

            if (total > 0 && price > 0) {
                const amount = total / price;
                amountInput.value = amount.toFixed(5);
                if (estFeeEl) {
                    estFeeEl.textContent = `${(amount * 0.001).toFixed(6)} ${activeTradeSymbol}`;
                }
            } else if (!totalInput.value.trim()) {
                amountInput.value = '';
                if (estFeeEl) estFeeEl.textContent = '--';
            }
        }

        function submitTradeOrder() {
            const amountInput = document.getElementById('tradeAmountInput');
            const priceInput = document.getElementById('tradePriceInput');
            const amtText = amountInput && amountInput.value.trim() ? amountInput.value.trim() : '1.0000';
            const prcText = priceInput && priceInput.value.trim() ? priceInput.value.trim() : '564.96';
            const actionWord = tradeSide === 'buy' ? 'Buy' : 'Sell';
            showAssetToast(`${actionWord} ${amtText} ${activeTradeSymbol} @ ${prcText} USDT`);
        }

        function selectAssetSubTab(subTabName) {
            try {
                const tabs = document.querySelectorAll('.asset-subtab');
                tabs.forEach((btn) => {
                    const isMatch = btn.getAttribute('data-subtab') === subTabName;
                    const indicator = btn.querySelector('.subtab-indicator');
                    if (isMatch) {
                        btn.classList.remove('text-textMuted', 'font-medium');
                        btn.classList.add('text-white', 'font-bold');
                        if (indicator) indicator.classList.remove('hidden');
                    } else {
                        btn.classList.remove('text-white', 'font-bold');
                        btn.classList.add('text-textMuted', 'font-medium');
                        if (indicator) indicator.classList.add('hidden');
                    }
                });
                if (subTabName !== 'Overview') {
                    showAssetToast(`${subTabName} wallet view`);
                }
            } catch (err) {
                console.error('Error selecting sub-tab:', err);
            }
        }

        function toggleBalanceVisibility() {
            try {
                balanceHidden = !balanceHidden;
                renderBalanceState();
            } catch (err) {
                console.error('Error toggling balance visibility:', err);
            }
        }

        function renderBalanceState() {
            const homeTotalEl = document.getElementById('homeTotalBalanceAmount');
            const homeApproxEl = document.getElementById('homeApproxBalanceSub');
            const homePnlEl = document.getElementById('homeTodayPnlValue');

            const assetsTotalEl = document.getElementById('totalBalanceAmount');
            const approxSubEl = document.getElementById('approxBalanceSub');
            const assetsPnlEl = document.getElementById('todayPnlValue');

            const assetIconEl = document.getElementById('assetBalanceIcon');
            const assetSymbolEl = document.getElementById('assetBalanceSymbol');
            const assetNameEl = document.getElementById('assetBalanceName');
            const usdtAmountEl = document.getElementById('usdtAssetAmount');
            const usdtSubEl = document.getElementById('usdtAssetSub');

            document.querySelectorAll('.active-currency-code').forEach((el) => {
                el.textContent = selectedCurrency;
            });

            if (assetIconEl) {
                assetIconEl.className = `w-9 h-9 rounded-full flex items-center justify-center shrink-0 ${USDT_ASSET_META.badgeClass}`;
                assetIconEl.innerHTML = USDT_ASSET_META.badgeInner;
            }
            if (assetSymbolEl) assetSymbolEl.textContent = USDT_ASSET_META.symbol;
            if (assetNameEl) assetNameEl.textContent = USDT_ASSET_META.name;

            if (homePnlEl) {
                homePnlEl.parentElement.className = `flex items-center gap-1 text-xs ${profitUsdt >= 0 ? 'text-brandGreen' : 'text-brandRed'} font-semibold cursor-pointer`;
            }
            if (assetsPnlEl) {
                assetsPnlEl.className = `${profitUsdt >= 0 ? 'text-brandGreen' : 'text-brandRed'} font-semibold truncate`;
            }

            updateAssetsPnlGraphColor();

            if (balanceHidden) {
                if (homeTotalEl) homeTotalEl.textContent = '********';
                if (homeApproxEl) homeApproxEl.textContent = '********';
                if (homePnlEl) homePnlEl.textContent = '********';

                if (assetsTotalEl) assetsTotalEl.textContent = '********';
                if (approxSubEl) approxSubEl.textContent = '********';
                if (assetsPnlEl) assetsPnlEl.textContent = '********';

                if (usdtAmountEl) usdtAmountEl.textContent = '********';
                if (usdtSubEl) usdtSubEl.textContent = '********';
                return;
            }

            const formattedNumber = formatBalanceNumber(currentUsdtBalance, selectedCurrency);
            const formattedPnl = formatPnlString(selectedCurrency);

            let secondaryEquivalent = `=KSh${formatNumber(currentUsdtBalance * kesPerUsdt, 2)}`;
            if (selectedCurrency === 'KES') {
                secondaryEquivalent = `=${formatNumber(currentUsdtBalance, 2)} USDT`;
            }

            if (homeTotalEl) homeTotalEl.textContent = formattedNumber;
            if (homeApproxEl) homeApproxEl.textContent = secondaryEquivalent;
            if (homePnlEl) homePnlEl.textContent = formattedPnl;

            if (assetsTotalEl) assetsTotalEl.textContent = formattedNumber;
            if (approxSubEl) approxSubEl.textContent = secondaryEquivalent;
            if (assetsPnlEl) assetsPnlEl.textContent = formattedPnl;

            if (usdtAmountEl) usdtAmountEl.textContent = formatNumber(currentUsdtBalance, 0);
            if (usdtSubEl) usdtSubEl.textContent = formatSecondAssetPrice(currentUsdtBalance, selectedCurrency);
        }

        function openSelectHistorySheet() {
            try {
                const backdrop = document.getElementById('selectHistoryBackdrop');
                const sheet = document.getElementById('selectHistorySheet');
                if (backdrop) backdrop.classList.remove('hidden');
                if (sheet) sheet.classList.remove('hidden');
            } catch (err) {
                console.error('Error opening Select History sheet:', err);
            }
        }

        function closeSelectHistorySheet() {
            try {
                const backdrop = document.getElementById('selectHistoryBackdrop');
                const sheet = document.getElementById('selectHistorySheet');
                if (backdrop) backdrop.classList.add('hidden');
                if (sheet) sheet.classList.add('hidden');
            } catch (err) {
                console.error('Error closing Select History sheet:', err);
            }
        }

        function renderHistoryRowMarkup(item, isDepositRow) {
            const clickAttr = isDepositRow
                ? `onclick="openDepositDetailsByRecordId(${item.id ?? -1})"`
                : '';
            const cursorClass = isDepositRow ? 'cursor-pointer hover:bg-white/[0.02] transition' : '';
            const amountClass = isDepositRow ? 'text-brandGreen font-bold' : (item.amountClass || 'text-brandGreen font-semibold');

            return `
                <div ${clickAttr} class="py-4 flex items-start justify-between ${cursorClass}">
                    <div>
                        <div class="text-[15px] font-semibold text-white leading-snug">${item.title}</div>
                        <div class="text-xs text-textMuted mt-1.5 leading-snug">${item.date}</div>
                    </div>
                    <div class="text-right">
                        <div class="text-[15px] ${amountClass} leading-snug">${item.amount}</div>
                        ${(!isDepositRow && item.subAmount) ? `<div class="text-xs text-textMuted mt-1 leading-snug">${item.subAmount}</div>` : ''}
                        <div class="text-xs text-textMuted mt-1 leading-snug">${item.status}</div>
                    </div>
                </div>
            `;
        }

        function renderAssetsHistoryList() {
            const labelEl = document.getElementById('historySelectedTypeLabel');
            const subLabelEl = document.getElementById('historyHeaderSubLabel');
            const listEl = document.getElementById('assetsHistoryList');
            if (labelEl) labelEl.textContent = selectedHistoryType;
            if (subLabelEl) subLabelEl.textContent = selectedHistoryType;
            if (!listEl) return;

            if (selectedHistoryType === 'Deposit') {
                if (!DEPOSIT_HISTORY_ITEMS.length) {
                    listEl.innerHTML = `<div class="py-16 text-center text-xs text-textMuted">No Deposit records found</div>`;
                    return;
                }
                listEl.innerHTML = DEPOSIT_HISTORY_ITEMS.map((item) => renderHistoryRowMarkup(item, true)).join('');
                return;
            }

            if (selectedHistoryType === 'Overall') {
                if (!OVERALL_HISTORY_ITEMS.length) {
                    listEl.innerHTML = `<div class="py-16 text-center text-xs text-textMuted">No Overall records found</div>`;
                    return;
                }
                listEl.innerHTML = OVERALL_HISTORY_ITEMS.map((item) => renderHistoryRowMarkup(item, item.category === 'Deposit')).join('');
                return;
            }

            const filteredItems = OVERALL_HISTORY_ITEMS.filter((item) => item.category === selectedHistoryType);
            if (!filteredItems.length) {
                listEl.innerHTML = `<div class="py-16 text-center text-xs text-textMuted">No ${selectedHistoryType} records found</div>`;
                return;
            }
            listEl.innerHTML = filteredItems.map((item) => renderHistoryRowMarkup(item, false)).join('');
        }

        function openSelectTypeSheet() {
            const optionsContainer = document.getElementById('selectTypeOptions');
            const backdrop = document.getElementById('selectTypeBackdrop');
            const sheet = document.getElementById('selectTypeSheet');
            if (!optionsContainer || !backdrop || !sheet) return;

            optionsContainer.innerHTML = HISTORY_TYPES.map((typeName) => {
                const isSelected = selectedHistoryType === typeName;
                return `
                    <button type="button" onclick="selectHistoryType('${typeName}')" class="w-full px-5 py-3.5 flex items-center justify-between text-left hover:bg-white/5 transition cursor-pointer">
                        <span class="text-[15px] ${isSelected ? 'font-bold text-white' : 'font-semibold text-textLight'}">${typeName}</span>
                        ${isSelected ? `<svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/></svg>` : ''}
                    </button>
                `;
            }).join('');

            backdrop.classList.remove('hidden');
            sheet.classList.remove('hidden');
        }

        function closeSelectTypeSheet() {
            const backdrop = document.getElementById('selectTypeBackdrop');
            const sheet = document.getElementById('selectTypeSheet');
            if (backdrop) backdrop.classList.add('hidden');
            if (sheet) sheet.classList.add('hidden');
        }

        function selectHistoryType(typeName) {
            selectedHistoryType = typeName;
            closeSelectTypeSheet();
            renderAssetsHistoryList();
        }

        function openDepositDetailsByRecord(item) {
            if (!item) return;

            const amtEl = document.getElementById('detailAmountTitle');
            const statusTextEl = document.getElementById('detailStatusText');
            const netEl = document.getElementById('detailNetwork');
            const addrEl = document.getElementById('detailAddress');
            const txidEl = document.getElementById('detailTxid');
            const walletEl = document.getElementById('detailWallet');
            const dateEl = document.getElementById('detailDate');
            const viewEl = document.getElementById('depositDetailsView');

            if (amtEl) amtEl.textContent = item.amount || '';
            if (statusTextEl) statusTextEl.textContent = item.status || 'Processing';
            if (netEl) netEl.textContent = item.network || 'TRX';
            if (addrEl) addrEl.textContent = item.address || '';
            if (txidEl) txidEl.textContent = item.txid || '';
            if (walletEl) walletEl.textContent = item.wallet || 'Spot Wallet';
            if (dateEl) dateEl.textContent = item.date || '';
            if (viewEl) viewEl.classList.remove('hidden');
            syncMascotVisibility();
        }

        function openDepositDetailsByRecordId(recordId) {
            const match =
                DEPOSIT_HISTORY_ITEMS.find((d) => d.id === recordId) ||
                OVERALL_HISTORY_ITEMS.find((o) => o.category === 'Deposit' && o.id === recordId) ||
                (latestNotifiableTx && latestNotifiableTx.category === 'Deposit' ? latestNotifiableTx : null) ||
                DEPOSIT_HISTORY_ITEMS[0];
            openDepositDetailsByRecord(match);
        }

        function closeDepositDetails() {
            const viewEl = document.getElementById('depositDetailsView');
            if (viewEl) viewEl.classList.add('hidden');
            syncMascotVisibility();
        }

        async function copyDepositField(elementId, noticeText) {
            const el = document.getElementById(elementId);
            const text = el ? el.textContent.trim() : '';
            if (!text) return;
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(text);
                }
            } catch (_e) {}
            showAssetToast(noticeText);
        }

        function openAssetsOverallHistory() {
            try {
                closeSelectHistorySheet();
                selectedHistoryType = 'Overall';
                renderAssetsHistoryList();
                const historyView = document.getElementById('assetsHistoryView');
                if (historyView) {
                    historyView.classList.remove('hidden');
                }
                syncMascotVisibility();
            } catch (err) {
                console.error('Error opening Assets Overall history:', err);
            }
        }

        function closeAssetsOverallHistory() {
            try {
                closeSelectTypeSheet();
                closeDepositDetails();
                const historyView = document.getElementById('assetsHistoryView');
                if (historyView) {
                    historyView.classList.add('hidden');
                }
                syncMascotVisibility();
            } catch (err) {
                console.error('Error closing Assets Overall history:', err);
            }
        }

        function showAssetToast(message) {
            try {
                const toast = document.getElementById('assetToast');
                if (!toast) return;
                toast.textContent = message;
                toast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(() => {
                    toast.classList.add('hidden');
                }, 1800);
            } catch (err) {
                console.error('Error showing toast:', err);
            }
        }

        function initDraggableMascot() {
            try {
                const mascot = document.getElementById('floatingMascot');
                const frame = document.getElementById('mobileFrame');
                if (!mascot || !frame) return;

                let isDragging = false;
                let hasMoved = false;
                let startClientX = 0;
                let startClientY = 0;
                let originLeft = 0;
                let originTop = 0;

                const clampPosition = (left, top) => {
                    const frameRect = frame.getBoundingClientRect();
                    const size = mascot.offsetWidth || 48;
                    const maxLeft = Math.max(8, frameRect.width - size - 8);
                    const maxTop = Math.max(12, frameRect.height - size - 110);
                    return {
                        left: Math.min(maxLeft, Math.max(8, left)),
                        top: Math.min(maxTop, Math.max(12, top))
                    };
                };

                mascot.addEventListener('pointerdown', (e) => {
                    isDragging = true;
                    hasMoved = false;
                    startClientX = e.clientX;
                    startClientY = e.clientY;
                    originLeft = parseFloat(mascot.style.left) || 356;
                    originTop = parseFloat(mascot.style.top) || 680;
                    mascot.setPointerCapture(e.pointerId);
                });

                mascot.addEventListener('pointermove', (e) => {
                    if (!isDragging) return;
                    const dx = e.clientX - startClientX;
                    const dy = e.clientY - startClientY;
                    if (Math.hypot(dx, dy) > 4) {
                        hasMoved = true;
                    }
                    const nextPos = clampPosition(originLeft + dx, originTop + dy);
                    mascot.style.left = `${nextPos.left}px`;
                    mascot.style.top = `${nextPos.top}px`;
                });

                const finishDrag = (e) => {
                    if (!isDragging) return;
                    isDragging = false;
                    if (mascot.hasPointerCapture(e.pointerId)) {
                        mascot.releasePointerCapture(e.pointerId);
                    }
                    if (!hasMoved) {
                        openNotificationShade();
                    }
                };

                mascot.addEventListener('pointerup', finishDrag);
                mascot.addEventListener('pointercancel', finishDrag);

                const positionLowerRight = () => {
                    const frameRect = frame.getBoundingClientRect();
                    const size = mascot.offsetWidth || 48;
                    const rightEdgeLeft = frameRect.width - size - 12;
                    const lowerRightTop = frameRect.height - size - 112;
                    return clampPosition(rightEdgeLeft, lowerRightTop);
                };

                const initialClamped = positionLowerRight();
                mascot.style.left = `${initialClamped.left}px`;
                mascot.style.top = `${initialClamped.top}px`;

                window.addEventListener('resize', () => {
                    const clamped = positionLowerRight();
                    mascot.style.left = `${clamped.left}px`;
                    mascot.style.top = `${clamped.top}px`;
                });
            } catch (err) {
                console.error('Error initializing draggable mascot:', err);
            }
        }

        async function registerNotificationServiceWorker() {
            if (!('serviceWorker' in navigator)) return;
            try {
                const reg = await navigator.serviceWorker.register('./sw.js', { scope: './' });
                if ('periodicSync' in reg) {
                    try {
                        await reg.periodicSync.register('binance-latest-tx-sync', {
                            minInterval: 15 * 60 * 1000
                        });
                    } catch (_psErr) {}
                }
            } catch (_err) {}
        }

        window.addEventListener('DOMContentLoaded', () => {
            syncConversionRatesFromWatchlist();
            renderBalanceState();
            renderAssetsHistoryList();
            renderWatchlistRows();
            syncLatestTransactionState(latestNotifiableTx, false);
            scheduleEntryNotificationAfter10Seconds();
            updateShadeClock();
            fetchLiveMarketTickers();
            setInterval(() => fetchLiveMarketTickers(), 3000);
            setInterval(pollLatestTransactionFromServer, TRANSACTION_POLL_INTERVAL_MS);
            setInterval(updateShadeClock, 15000);
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    pollLatestTransactionFromServer();
                }
            });
            startBannerRotation();
            initBannerSwipeScroll();
            startSearchTickerRotation();
            initDraggableMascot();
            initHomePullToRefresh();
            registerNotificationServiceWorker();

            setTimeout(() => {
                const splash = document.getElementById('splashScreen');
                if (splash) {
                    splash.style.opacity = '0';
                    splash.style.pointerEvents = 'none';
                    setTimeout(() => {
                        splash.style.display = 'none';
                    }, 500);
                }
            }, 4000);
        });
    </script>
<?php endif; ?>
</body>
</html>
<?php ob_end_flush(); ?>
