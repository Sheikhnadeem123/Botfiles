<?php
// ================= CONFIGURATION =================
$BOT_TOKEN    = '9236655842:AAEHJxT04hxMcNETZjorHArQxjURTtnv5pA';      // From @BotFather
$BOT_USERNAME = '@NadyModsFilesbot';      // Without the @ symbol
$STORAGE_CHAT = '--1005799079838';           // Your private channel ID (Bot must be Admin)
$EXPIRE_SEC   = 1800;                       // 30 minutes = 1800 seconds
// =================================================

$API_URL = "https://api.telegram.org/bot$BOT_TOKEN/";

// Initialize SQLite Database
$db = new PDO('sqlite:files.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE IF NOT EXISTS shared_files (
    code TEXT PRIMARY KEY,
    storage_msg_id INTEGER,
    expires_at INTEGER
)");

// Helper function to call Telegram API
function tgRequest($method, $params = []) {
    global $API_URL;
    $ch = curl_init($API_URL . $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}

// 1. CLEANUP EXPIRED FILES (Runs automatically on every request)
function cleanupExpiredFiles($db, $storageChat) {
    $now = time();
    $stmt = $db->prepare("SELECT code, storage_msg_id FROM shared_files WHERE expires_at <= ?");
    $stmt->execute([$now]);
    $expired = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($expired as $row) {
        // Delete from private storage channel
        tgRequest('deleteMessage', [
            'chat_id'    => $storageChat,
            'message_id' => $row['storage_msg_id']
        ]);
        // Delete from database
        $del = $db->prepare("DELETE FROM shared_files WHERE code = ?");
        $del->execute([$row['code']]);
    }
}

cleanupExpiredFiles($db, $STORAGE_CHAT);

// Read incoming Telegram update
$update = json_decode(file_get_contents('php://input'), true);
if (!$update || !isset($update['message'])) {
    exit('OK');
}

$msg     = $update['message'];
$chatId  = $msg['chat']['id'];
$msgId   = $msg['message_id'];
$text    = $msg['text'] ?? '';

// 2. HANDLE DOWNLOAD LINKS (/start <code_id>)
if (strpos($text, '/start ') === 0) {
    $code = trim(substr($text, 7));
    $stmt = $db->prepare("SELECT storage_msg_id, expires_at FROM shared_files WHERE code = ?");
    $stmt->execute([$code]);
    $file = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($file && $file['expires_at'] > time()) {
        $minsLeft = ceil(($file['expires_at'] - time()) / 60);
        
        // Copy file from storage channel to user (hides channel name)
        $sent = tgRequest('copyMessage', [
            'chat_id'      => $chatId,
            'from_chat_id' => $STORAGE_CHAT,
            'message_id'   => $file['storage_msg_id'],
            'caption'      => "⏳ Available for ~{$minsLeft} more minute(s)."
        ]);

        if (!($sent['ok'] ?? false)) {
            tgRequest('sendMessage', ['chat_id' => $chatId, 'text' => '❌ File could not be retrieved.']);
        }
    } else {
        tgRequest('sendMessage', [
            'chat_id' => $chatId,
            'text'    => '❌ This link has expired or does not exist (files are deleted after 30 minutes).'
        ]);
    }
    exit('OK');
}

// 3. HANDLE WELCOME MESSAGE
if ($text === '/start') {
    tgRequest('sendMessage', [
        'chat_id' => $chatId,
        'text'    => "👋 Send me any file (document, video, photo, or audio) and I will generate a shareable link valid for 30 minutes."
    ]);
    exit('OK');
}

// 4. HANDLE FILE UPLOADS
$hasMedia = isset($msg['document']) || isset($msg['video']) || isset($msg['audio']) || isset($msg['photo']) || isset($msg['voice']);

if ($hasMedia) {
    // Copy file to the private storage channel
    $stored = tgRequest('copyMessage', [
        'chat_id'      => $STORAGE_CHAT,
        'from_chat_id' => $chatId,
        'message_id'   => $msgId
    ]);

    if ($stored['ok'] ?? false) {
        $storageMsgId = $stored['result']['message_id'];
        $code         = bin2hex(random_bytes(6)); // 12-char unique code
        $expiresAt    = time() + $EXPIRE_SEC;

        $stmt = $db->prepare("INSERT INTO shared_files (code, storage_msg_id, expires_at) VALUES (?, ?, ?)");
        $stmt->execute([$code, $storageMsgId, $expiresAt]);

        $shareLink = "https://t.me/{$BOT_USERNAME}?start={$code}";

        tgRequest('sendMessage', [
            'chat_id'    => $chatId,
            'parse_mode' => 'HTML',
            'text'       => "✅ <b>File Uploaded!</b>\n\n"
                          . "🔗 <b>Share Link:</b>\n<code>{$shareLink}</code>\n\n"
                          . "⏳ <i>This link and file will automatically expire in 30 minutes.</i>"
        ]);
    } else {
        tgRequest('sendMessage', [
            'chat_id' => $chatId,
            'text'    => '⚠️ Failed to store file. Make sure the bot is an Admin in the storage channel.'
        ]);
    }
    exit('OK');
}
