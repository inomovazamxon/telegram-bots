<?php
/*
 * Post Bot — Telegram kanalni avtomatlashtirish.
 *
 *  • Rejali postlar: admin botga istalgan xabar (matn/rasm/video/fayl) yuboradi va
 *    vaqtini tanlaydi — bot o'z vaqtida kanalga joylaydi (cron). /queue — navbat, o'chirish
 *  • Majburiy obuna: foydalanuvchi kanal(lar)ga obuna bo'lmaguncha bonusni olmaydi
 *  • Guruhda: obuna bo'lmaganlarning xabari o'chiriladi va ogohlantiriladi
 *  • Statistika: obunachilar soni har soatda saqlanadi, /stats — o'sish grafigi
 */
require_once __DIR__ . '/../lib/telegram.php';

$bot = new Bot(__DIR__, ['channel_id' => '', 'required_channels' => [], 'bonus_text' => '🎁 Rahmat! Obuna tasdiqlandi.']);
$db = $bot->db;
$REQUIRED = array_values(array_filter(array_map('trim', (array)$bot->cfg('required_channels'))));

$db->exec("
CREATE TABLE IF NOT EXISTS posts (id INTEGER PRIMARY KEY, from_chat INTEGER, message_id INTEGER, preview TEXT,
    publish_at TEXT, status TEXT DEFAULT 'pending');
CREATE TABLE IF NOT EXISTS stats (day TEXT PRIMARY KEY, members INTEGER);
CREATE TABLE IF NOT EXISTS pending_deletes (chat_id INTEGER, message_id INTEGER, at INTEGER);
");

/* ───────────── Majburiy obuna ───────────── */

function missing_channels(int $uid): array
{
    global $bot, $REQUIRED;
    $missing = [];
    foreach ($REQUIRED as $ch) {
        $m = $bot->call('getChatMember', ['chat_id' => $ch, 'user_id' => $uid]);
        if ($m === null) {
            $bot->log("Obunani tekshirib bo'lmadi ($ch) — bot kanalda admin ekanini tekshiring");
        } elseif (in_array($m['status'], ['left', 'kicked'], true)) {
            $missing[] = $ch;
        }
    }
    return $missing;
}

function subscribe_kb(array $channels): array
{
    global $bot;
    $buttons = [];
    foreach ($channels as $ch) {
        $chat = $bot->call('getChat', ['chat_id' => $ch]) ?? [];
        $url = !empty($chat['username']) ? "https://t.me/{$chat['username']}" : ($chat['invite_link'] ?? 'https://t.me');
        $buttons[] = ['text' => '➕ ' . ($chat['title'] ?? $ch), 'url' => $url];
    }
    $buttons[] = ["✅ Obuna bo'ldim", 'check_sub'];
    return ikb($buttons, 1);
}

$bot->command('start', function (Ctx $c) use ($bot) {
    if (!$c->isPrivate()) {
        return;
    }
    if ($bot->isAdmin($c->uid)) {
        $c->reply("👋 Admin panel\n\n• Kanalga post rejalash uchun menga istalgan xabar yuboring (matn, rasm, video...)\n"
            . "• /queue — navbatdagi postlar\n• /stats — kanal statistikasi");
        return;
    }
    if ($missing = missing_channels($c->uid)) {
        $c->reply("Botdan foydalanish uchun quyidagi kanal(lar)ga obuna bo'ling 👇", subscribe_kb($missing));
        return;
    }
    $c->reply($bot->cfg('bonus_text'));
});

$bot->callback('check_sub', function (Ctx $c) use ($bot) {
    if (missing_channels($c->uid)) {
        $c->answer("❗️ Hali barcha kanallarga obuna bo'lmadingiz", true);
        return;
    }
    $c->edit('✅ Obuna tasdiqlandi!');
    $c->reply($bot->cfg('bonus_text'));
    $c->answer();
});

/** Guruhda obuna bo'lmaganlarning xabarini o'chiradi (bot guruhda admin bo'lishi kerak) */
$bot->message(fn(Ctx $c) => in_array($c->chatType(), ['group', 'supergroup'], true), function (Ctx $c) use ($bot, $db, $REQUIRED) {
    if (!$REQUIRED || !empty($c->from['is_bot']) || $bot->isAdmin($c->uid) || !missing_channels($c->uid)) {
        return;
    }
    if (!$bot->call('deleteMessage', ['chat_id' => $c->chatId, 'message_id' => $c->msg['message_id']])) {
        return;
    }
    $mention = '<a href="tg://user?id=' . $c->uid . '">' . h($c->name() ?: 'Foydalanuvchi') . '</a>';
    $warn = $c->reply("$mention, guruhda yozish uchun kanalga obuna bo'ling 👇", subscribe_kb($REQUIRED));
    if ($warn) {
        // Ogohlantirish 30 soniyadan keyin o'chiriladi (cron)
        $db->prepare('INSERT INTO pending_deletes VALUES (?, ?, ?)')->execute([$c->chatId, $warn['message_id'], time() + 30]);
    }
});

/* ───────────── Rejali postlar (admin) ───────────── */

$bot->command('queue', function (Ctx $c) use ($bot, $db) {
    if (!$c->isPrivate() || !$bot->isAdmin($c->uid)) {
        return;
    }
    $rows = $db->query("SELECT * FROM posts WHERE status = 'pending' ORDER BY publish_at")->fetchAll();
    if (!$rows) {
        $c->reply("📭 Navbat bo'sh.");
        return;
    }
    foreach ($rows as $p) {
        $c->reply('🕐 <b>' . date('d.m H:i', strtotime($p['publish_at'])) . "</b>\n" . h($p['preview']),
            ikb([["🗑 O'chirish", "del:{$p['id']}"]]));
    }
});

$bot->callback('del', function (Ctx $c, string $id) use ($bot, $db) {
    if (!$bot->isAdmin($c->uid)) {
        $c->answer();
        return;
    }
    $db->prepare("UPDATE posts SET status = 'deleted' WHERE id = ? AND status = 'pending'")->execute([(int)$id]);
    $c->edit("🗑 O'chirildi");
    $c->answer();
});

$bot->command('stats', function (Ctx $c) use ($bot, $db) {
    if (!$c->isPrivate() || !$bot->isAdmin($c->uid)) {
        return;
    }
    save_stats();
    $rows = array_reverse($db->query('SELECT * FROM stats ORDER BY day DESC LIMIT 14')->fetchAll());
    if (!$rows) {
        $c->reply('⚠️ Statistika olinmadi. Bot kanalda admin ekanini tekshiring.');
        return;
    }
    $current = (int)end($rows)['members'];
    $peak = max(1, max(array_map(fn($r) => (int)$r['members'], $rows)));
    $bars = implode("\n", array_map(fn($r) => '<code>' . substr($r['day'], 5) . ' '
        . str_repeat('█', max(1, (int)round($r['members'] / $peak * 16))) . " {$r['members']}</code>", $rows));
    $growth = function (int $days) use ($db, $current) {
        $q = $db->prepare('SELECT members FROM stats WHERE day <= ? ORDER BY day DESC LIMIT 1');
        $q->execute([date('Y-m-d', strtotime("-$days days"))]);
        $old = $q->fetchColumn();
        return $old === false ? '—' : sprintf('%+d', $current - (int)$old);
    };
    $sent = $db->query("SELECT COUNT(*) FROM posts WHERE status = 'sent'")->fetchColumn();
    $pending = $db->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")->fetchColumn();
    $c->reply("📊 <b>Kanal statistikasi</b>\n\n👥 Obunachilar: <b>$current</b>\n"
        . "📈 1 kunda: {$growth(1)} · 7 kunda: {$growth(7)} · 30 kunda: {$growth(30)}\n"
        . "📝 Joylangan postlar: $sent · navbatda: $pending\n\n$bars");
});

$bot->state('schedule.custom', function (Ctx $c) {
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})\s+(\d{1,2}):(\d{2})$/', trim($c->text ?? ''), $m)
        || !checkdate((int)$m[2], (int)$m[1], (int)date('Y')) || (int)$m[3] > 23 || (int)$m[4] > 59) {
        $c->reply('Format: <code>KK.OO SS:DD</code>, masalan <code>25.12 09:30</code>');
        return;
    }
    $t = mktime((int)$m[3], (int)$m[4], 0, (int)$m[2], (int)$m[1], (int)date('Y'));
    if ($t < time()) {
        $t = strtotime('+1 year', $t);
    }
    $postId = (int)$c->get('post_id');
    $c->clear();
    set_time($c, $postId, $t, false);
});

/** Admin yuborgan har qanday shaxsiy xabar — kanal uchun yangi post */
$bot->message(fn(Ctx $c) => $c->isPrivate(), function (Ctx $c) use ($bot, $db) {
    if (!$bot->isAdmin($c->uid)) {
        $c->reply('Boshlash uchun /start bosing.');
        return;
    }
    $types = ['photo', 'video', 'document', 'audio', 'voice', 'animation', 'video_note', 'sticker', 'poll', 'location'];
    $type = 'xabar';
    foreach ($types as $t) {
        if (isset($c->msg[$t])) {
            $type = $t;
            break;
        }
    }
    $preview = mb_substr($c->msg['text'] ?? $c->msg['caption'] ?? "[$type]", 0, 80);
    $db->prepare("INSERT INTO posts (from_chat, message_id, preview, status) VALUES (?, ?, ?, 'draft')")
        ->execute([$c->chatId, $c->msg['message_id'], $preview]);
    $pid = $db->lastInsertId();
    $buttons = [];
    foreach (['now' => '⚡ Hozir', '1h' => '🕐 1 soatdan keyin', '3h' => '🕒 3 soatdan keyin',
              'tomorrow' => '🌅 Ertaga 09:00', 'custom' => '✍️ Vaqtni yozish'] as $opt => $label) {
        $buttons[] = [$label, "when:$pid:$opt"];
    }
    $c->reply('Qachon joylaymiz?', ikb($buttons, 1, 2, 2), ['reply_parameters' => ['message_id' => $c->msg['message_id']]]);
});

$bot->callback('when', function (Ctx $c, string $postId, string $opt) use ($bot) {
    if (!$bot->isAdmin($c->uid)) {
        $c->answer();
        return;
    }
    $c->answer();
    if ($opt === 'custom') {
        $c->update(['post_id' => (int)$postId]);
        $c->setState('schedule.custom');
        $c->edit('Vaqtni yozing: <code>KK.OO SS:DD</code> (masalan 25.12 09:30)');
        return;
    }
    $t = match ($opt) {
        '1h' => strtotime('+1 hour'),
        '3h' => strtotime('+3 hours'),
        'tomorrow' => strtotime('tomorrow 09:00'),
        default => time(),
    };
    set_time($c, (int)$postId, $t, true);
    if ($opt === 'now') {
        publish_due();
    }
});

function set_time(Ctx $c, int $postId, int $t, bool $edit): void
{
    global $db;
    $db->prepare("UPDATE posts SET publish_at = ?, status = 'pending' WHERE id = ? AND status IN ('draft', 'pending')")
        ->execute([date('Y-m-d\TH:i', $t), $postId]);
    $text = "✅ Post navbatga qo'shildi: <b>" . date('d.m H:i', $t) . '</b>';
    $edit ? $c->edit($text) : $c->reply($text);
}

function publish_due(): void
{
    global $db, $bot;
    $q = $db->prepare("SELECT * FROM posts WHERE status = 'pending' AND publish_at <= ?");
    $q->execute([date('Y-m-d\TH:i')]);
    foreach ($q->fetchAll() as $p) {
        // Avval "band" qilamiz — cron va "Hozir" tugmasi bir vaqtda ishlasa ham post bir marta chiqadi
        $lock = $db->prepare("UPDATE posts SET status = 'sending' WHERE id = ? AND status = 'pending'");
        $lock->execute([$p['id']]);
        if ($lock->rowCount() === 0) {
            continue;
        }
        if ($bot->call('copyMessage', ['chat_id' => $bot->cfg('channel_id'), 'from_chat_id' => $p['from_chat'], 'message_id' => $p['message_id']])) {
            $db->prepare("UPDATE posts SET status = 'sent' WHERE id = ?")->execute([$p['id']]);
            $bot->notifyAdmins('📢 Post joylandi: ' . h($p['preview']));
        } else {
            $db->prepare("UPDATE posts SET status = 'error' WHERE id = ?")->execute([$p['id']]);
            $bot->notifyAdmins('⚠️ Post joylanmadi: ' . h((string)$bot->lastError));
        }
    }
}

function save_stats(): void
{
    global $db, $bot;
    $count = $bot->call('getChatMemberCount', ['chat_id' => $bot->cfg('channel_id')]);
    if ($count === null) {
        return;
    }
    $db->prepare('INSERT OR REPLACE INTO stats (day, members) VALUES (?, ?)')->execute([date('Y-m-d'), (int)$count]);
}

/* ───────────── Rejali ishlar (cron har daqiqada) ───────────── */
$bot->cron(function (Bot $bot) use ($db) {
    publish_due();
    $hour = date('Y-m-d H');
    if ($bot->kv('stats_hour') !== $hour) {        // statistika soatiga bir marta
        $bot->setKv('stats_hour', $hour);
        save_stats();
    }
    $q = $db->prepare('SELECT * FROM pending_deletes WHERE at <= ?');
    $q->execute([time()]);
    foreach ($q->fetchAll() as $d) {
        $bot->call('deleteMessage', ['chat_id' => $d['chat_id'], 'message_id' => $d['message_id']]);
    }
    $db->prepare('DELETE FROM pending_deletes WHERE at <= ?')->execute([time()]);
});

$bot->run();
