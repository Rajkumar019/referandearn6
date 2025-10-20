<?php
// Bot configuration
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: 'Place_Your_Token_Here');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', 'users.json');
define('ERROR_LOG', 'error.log');

// Set content type
header('Content-Type: application/json');

// Error logging
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$timestamp] $message\n", FILE_APPEND);
}

// Data management
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            file_put_contents(USERS_FILE, json_encode([]));
            chmod(USERS_FILE, 0666);
        }
        $data = file_get_contents(USERS_FILE);
        $users = json_decode($data, true);
        return is_array($users) ? $users : [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

function saveUsers($users) {
    try {
        $result = file_put_contents(USERS_FILE, json_encode($users, JSON_PRETTY_PRINT));
        if ($result === false) {
            throw new Exception("Failed to write to users file");
        }
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        return false;
    }
}

// Message sending with inline keyboard
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage';
        $options = [
            'http' => [
                'header' => "Content-type: application/x-www-form-urlencoded\r\n",
                'method' => 'POST',
                'content' => http_build_query($params),
                'timeout' => 5
            ]
        ];
        
        $context = stream_context_create($options);
        $result = file_get_contents($url, false, $context);
        return $result !== false;
    } catch (Exception $e) {
        logError("Send message failed for chat $chat_id: " . $e->getMessage());
        return false;
    }
}

// Set webhook
function setWebhook($url) {
    try {
        $result = file_get_contents(API_URL . 'setWebhook?url=' . urlencode($url));
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Set webhook failed: " . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// Delete webhook
function deleteWebhook() {
    try {
        $result = file_get_contents(API_URL . 'deleteWebhook');
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Delete webhook failed: " . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// Get webhook info
function getWebhookInfo() {
    try {
        $result = file_get_contents(API_URL . 'getWebhookInfo');
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Get webhook info failed: " . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// Main keyboard
function getMainKeyboard() {
    return [
        [['text' => '💰 Earn', 'callback_data' => 'earn'], ['text' => '💳 Balance', 'callback_data' => 'balance']],
        [['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'], ['text' => '👥 Referrals', 'callback_data' => 'referrals']],
        [['text' => '🏧 Withdraw', 'callback_data' => 'withdraw'], ['text' => '❓ Help', 'callback_data' => 'help']]
    ];
}

// Process commands and callbacks
function processUpdate($update) {
    $users = loadUsers();
    
    if (isset($update['message'])) {
        $message = $update['message'];
        $chat_id = $message['chat']['id'];
        $text = trim($message['text'] ?? '');
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        if (strpos($text, '/start') === 0) {
            $parts = explode(' ', $text);
            $ref = $parts[1] ?? null;
            
            if ($ref && !$users[$chat_id]['referred_by']) {
                foreach ($users as $id => $user) {
                    if (isset($user['ref_code']) && $user['ref_code'] === $ref && $id != $chat_id) {
                        $users[$chat_id]['referred_by'] = $id;
                        $users[$id]['referrals'] = ($users[$id]['referrals'] ?? 0) + 1;
                        $users[$id]['balance'] = ($users[$id]['balance'] ?? 0) + 50; // Referral bonus
                        sendMessage($id, "🎉 New referral! +50 points bonus!");
                        break;
                    }
                }
            }
            
            $ref_code = $users[$chat_id]['ref_code'];
            $msg = "Welcome to Earning Bot!\n\nEarn points, invite friends, and withdraw your earnings!\n\nYour referral code: <b>$ref_code</b>\n\nShare your referral link to earn 50 points for each new user!";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
        // Handle other commands
        elseif ($text === '/balance') {
            $balance = $users[$chat_id]['balance'] ?? 0;
            $referrals = $users[$chat_id]['referrals'] ?? 0;
            $msg = "💳 Your Balance\n\nPoints: $balance\nReferrals: $referrals";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
        elseif ($text === '/help') {
            $msg = "❓ Help Guide\n\n💰 Earn: Get 10 points every minute\n👥 Referrals: Earn 50 points for each friend who joins\n🏆 Leaderboard: See top earners\n🏧 Withdraw: Cash out your points (min 100 points)\n\nUse the buttons below to navigate!";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } elseif (isset($update['callback_query'])) {
        $callback_query = $update['callback_query'];
        $chat_id = $callback_query['message']['chat']['id'];
        $data = $callback_query['data'];
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        switch ($data) {
            case 'earn':
                $last_earn = $users[$chat_id]['last_earn'] ?? 0;
                $time_diff = time() - $last_earn;
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] = ($users[$chat_id]['balance'] ?? 0) + $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $balance = $users[$chat_id]['balance'];
                    $msg = "✅ You earned $earn points!\n\nNew balance: $balance points";
                }
                break;
                
            case 'balance':
                $balance = $users[$chat_id]['balance'] ?? 0;
                $referrals = $users[$chat_id]['referrals'] ?? 0;
                $msg = "💳 Your Balance\n\nPoints: $balance\nReferrals: $referrals";
                break;
                
            case 'leaderboard':
                // Sort users by balance
                $user_balances = [];
                foreach ($users as $id => $user_data) {
                    if (isset($user_data['balance'])) {
                        $user_balances[$id] = $user_data['balance'];
                    }
                }
                
                arsort($user_balances);
                $top_users = array_slice($user_balances, 0, 5, true);
                
                $msg = "🏆 Top Earners\n\n";
                $rank = 1;
                foreach ($top_users as $user_id => $balance) {
                    $short_id = substr($user_id, -4); // Show last 4 digits for privacy
                    $msg .= "$rank. User ...$short_id: $balance points\n";
                    $rank++;
                }
                
                if (empty($top_users)) {
                    $msg .= "No users yet! Be the first to earn points!";
                }
                break;
                
            case 'referrals':
                $ref_code = $users[$chat_id]['ref_code'] ?? 'N/A';
                $referrals = $users[$chat_id]['referrals'] ?? 0;
                $bot_username = explode(':', BOT_TOKEN)[0];
                $ref_link = "https://t.me/$bot_username?start=$ref_code";
                
                $msg = "👥 Referral System\n\n";
                $msg .= "Your referral code: <b>$ref_code</b>\n";
                $msg .= "Total referrals: $referrals\n\n";
                $msg .= "Invite your friends using this link:\n";
                $msg .= "<code>$ref_link</code>\n\n";
                $msg .= "💎 Earn 50 points for each friend who joins!";
                break;
                
            case 'withdraw':
                $min_withdraw = 100;
                $balance = $users[$chat_id]['balance'] ?? 0;
                
                if ($balance < $min_withdraw) {
                    $needed = $min_withdraw - $balance;
                    $msg = "🏧 Withdrawal\n\n";
                    $msg .= "Minimum withdrawal: $min_withdraw points\n";
                    $msg .= "Your current balance: $balance points\n";
                    $msg .= "You need $needed more points to withdraw!";
                } else {
                    $users[$chat_id]['balance'] = 0;
                    $msg = "🏧 Withdrawal Requested!\n\n";
                    $msg .= "Your withdrawal of $balance points has been received!\n";
                    $msg .= "Our team will process it within 24 hours.\n\n";
                    $msg .= "Thank you for using our bot!";
                }
                break;
                
            case 'help':
                $msg = "❓ Help Guide\n\n";
                $msg .= "💰 Earn: Get 10 points every minute\n";
                $msg .= "👥 Referrals: Earn 50 points for each friend\n";
                $msg .= "🏆 Leaderboard: See top earners\n";
                $msg .= "🏧 Withdraw: Cash out (min 100 points)\n\n";
                $msg .= "Use the buttons below to navigate the bot!";
                break;
                
            default:
                $msg = "❌ Unknown command. Please use the buttons below.";
                break;
        }
        
        sendMessage($chat_id, $msg, getMainKeyboard());
    }
    
    // Save users data
    saveUsers($users);
}

// Webhook handler
function handleWebhook() {
    try {
        $input = file_get_contents('php://input');
        $update = json_decode($input, true);
        
        if ($update) {
            processUpdate($update);
        }
        
        return ['status' => 'success', 'message' => 'Update processed'];
    } catch (Exception $e) {
        logError("Webhook handling failed: " . $e->getMessage());
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}

// Get bot info
function getBotInfo() {
    try {
        $result = file_get_contents(API_URL . 'getMe');
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Get bot info failed: " . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// Handle incoming request
$method = $_SERVER['REQUEST_METHOD'];
$request_uri = $_SERVER['REQUEST_URI'];
$query_string = $_SERVER['QUERY_STRING'] ?? '';

parse_str($query_string, $query_params);
$action = $query_params['action'] ?? '';

if ($method === 'POST') {
    // Handle Telegram webhook
    $response = handleWebhook();
    echo json_encode($response);
    
} elseif ($method === 'GET') {
    
    if ($action === 'set-webhook') {
        $webhook_url = $query_params['url'] ?? ('https://' . $_SERVER['HTTP_HOST'] . '/');
        $result = setWebhook($webhook_url);
        echo json_encode([
            'action' => 'set-webhook',
            'webhook_url' => $webhook_url,
            'result' => $result
        ]);
        
    } elseif ($action === 'delete-webhook') {
        $result = deleteWebhook();
        echo json_encode([
            'action' => 'delete-webhook',
            'result' => $result
        ]);
        
    } elseif ($action === 'webhook-info') {
        $result = getWebhookInfo();
        echo json_encode([
            'action' => 'webhook-info',
            'result' => $result
        ]);
        
    } elseif ($action === 'bot-info') {
        $result = getBotInfo();
        echo json_encode([
            'action' => 'bot-info',
            'result' => $result
        ]);
        
    } elseif ($action === 'health') {
        $users = loadUsers();
        $users_count = count($users);
        $error_log_exists = file_exists(ERROR_LOG);
        $users_file_exists = file_exists(USERS_FILE);
        
        echo json_encode([
            'status' => 'healthy',
            'service' => 'Telegram Bot Webhook',
            'timestamp' => date('Y-m-d H:i:s'),
            'users_count' => $users_count,
            'files' => [
                'error_log' => $error_log_exists,
                'users_file' => $users_file_exists
            ],
            'environment' => [
                'bot_token_set' => !empty(getenv('BOT_TOKEN')),
                'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown'
            ]
        ]);
        
    } else {
        // Default response for root path
        echo json_encode([
            'status' => 'online',
            'service' => 'Telegram Bot Webhook',
            'endpoints' => [
                'POST /' => 'Telegram webhook endpoint',
                'GET /?action=set-webhook' => 'Set webhook URL',
                'GET /?action=delete-webhook' => 'Delete webhook',
                'GET /?action=webhook-info' => 'Get webhook info',
                'GET /?action=bot-info' => 'Get bot info',
                'GET /?action=health' => 'Health check'
            ],
            'timestamp' => time(),
            'documentation' => 'This bot handles earning points, referrals, and withdrawals via Telegram webhooks.'
        ]);
    }
} else {
    // Method not allowed
    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'message' => 'Method not allowed'
    ]);
}
?>