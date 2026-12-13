<?php
/*
 * AI Yordamchi — mijozlarni 24/7 qo'llab-quvvatlovchi bot (Claude API).
 *
 *  • knowledge.txt dagi kompaniya ma'lumotlari asosida javob beradi (o'ylab topmaydi)
 *  • Mijoz qaysi tilda yozsa (o'zbek / rus) — shu tilda javob
 *  • Suhbat tarixi saqlanadi — oldingi savollarni eslab qoladi
 *  • «👨‍💼 Operator» — suhbat jonli operatorga o'tadi; operator mijoz xabariga
 *    Reply qilib javob beradi, javob mijozga yetkaziladi
 *  • /clear — tarixni tozalash, /stats — admin statistikasi
 *
 * Bir marta o'rnatish (shu papkada):  composer install
 */
require_once __DIR__ . '/../lib/telegram.php';
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;

// AI javoblari oddiy matn — HTML rejimi kerak emas
$bot = new Bot(__DIR__, ['operator_chat_id' => 0, 'anthropic_api_key' => '', 'parse_mode' => null]);
$db = $bot->db;

const HISTORY_LIMIT = 20;            // modelga yuboriladigan oxirgi xabarlar soni
const MODEL = 'claude-opus-5-5';
const OPERATOR_BTN = '👨‍💼 Operator';
const BACK_BTN = '🤖 AI yordamchiga qaytish';

$KNOWLEDGE = (string)@file_get_contents(__DIR__ . '/knowledge.txt');
$SYSTEM_PROMPT = <<<TXT
Siz kompaniyaning Telegram'dagi mijozlarni qo'llab-quvvatlash yordamchisisiz.

Qoidalar:
- Faqat quyidagi KOMPANIYA MA'LUMOTLARI ga tayanib javob bering. U yerda yo'q narsani o'ylab topmang:
  aniq javob bo'lmasa, buni ochiq ayting va «👨‍💼 Operator» tugmasini bosishni taklif qiling.
- Mijoz qaysi tilda yozsa (o'zbek yoki rus), o'sha tilda javob bering.
- Qisqa va samimiy yozing: odatda 1–4 gap. Telegram uchun oddiy matn ishlating —
  Markdown belgilari (**, #, ```) ishlatmang. Kerak bo'lsa 1–2 ta emoji qo'shing.
- Mijoz shikoyat qilsa yoki jonli odam bilan gaplashmoqchi bo'lsa — operator tugmasini taklif qiling.

KOMPANIYA MA'LUMOTLARI:
$KNOWLEDGE
TXT;

$db->exec("
CREATE TABLE IF NOT EXISTS messages (id INTEGER PRIMARY KEY, user_id INTEGER, role TEXT, content TEXT, created_at TEXT);
CREATE TABLE IF NOT EXISTS operator_mode (user_id INTEGER PRIMARY KEY);
");

function menu(bool $operator = false): array
{
    return rkb([$operator ? BACK_BTN : OPERATOR_BTN]);
}

function in_operator_mode(int $uid): bool
{
    global $db;
    $q = $db->prepare('SELECT 1 FROM operator_mode WHERE user_id = ?');
    $q->execute([$uid]);
    return (bool)$q->fetch();
}

function history(int $uid): array
{
    global $db;
    $q = $db->prepare('SELECT role, content FROM messages WHERE user_id = ? ORDER BY id DESC LIMIT ' . HISTORY_LIMIT);
    $q->execute([$uid]);
    $rows = array_reverse($q->fetchAll());
    // Tarix foydalanuvchi xabari bilan boshlanishi kerak
    while ($rows && $rows[0]['role'] !== 'user') {
        array_shift($rows);
    }
    return array_map(fn($r) => ['role' => $r['role'], 'content' => $r['content']], $rows);
}

function save_message(int $uid, string $role, string $content): void
{
    global $db;
    $db->prepare('INSERT INTO messages (user_id, role, content, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$uid, $role, $content, date('Y-m-d\TH:i:s')]);
}

/**
 * Claude'ga so'rov. Qaytaradi: ['text' => javob] yoki ['error' => mijozga ko'rsatiladigan matn].
 * Sinovlarda $CLAUDE o'zgaruvchisi bilan almashtiriladi.
 */
function claude_request(array $messages): array
{
    global $bot, $SYSTEM_PROMPT;
    if (!class_exists(Client::class)) {
        $bot->log("Anthropic SDK o'rnatilmagan: ai papkasida `composer install` bajaring");
        return ['error' => "⚠️ Texnik nosozlik. Iltimos, «👨‍💼 Operator» tugmasini bosing."];
    }
    $key = trim((string)$bot->cfg('anthropic_api_key'));
    // Kalit config.php dan, bo'lmasa ANTHROPIC_API_KEY yoki `ant auth login` profilidan olinadi
    $client = $key !== '' ? new Client(apiKey: $key) : new Client();
    try {
        $response = $client->beta->messages->create(
            maxTokens: 16000,
            messages: $messages,
            model: MODEL,
            system: $SYSTEM_PROMPT,
            // Tizim prompti va suhbat tarixi keshlanadi — har xabarda arzonroq va tezroq
            cacheControl: ['type' => 'ephemeral'],
            outputConfig: ['effort' => 'low'],          // chat uchun tez va tejamkor
            // Xavfsizlik filtri rad etsa, so'rov avtomatik boshqa modelda qayta bajariladi
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );
    } catch (RateLimitException) {
        return ['error' => "⏳ Hozir so'rovlar juda ko'p. Bir daqiqadan so'ng qayta yozing yoki operatorga murojaat qiling."];
    } catch (APIStatusException $e) {
        $bot->log("Claude API xatosi {$e->status}: " . $e->getAPIMessage());
        return ['error' => "⚠️ Texnik nosozlik. Iltimos, «👨‍💼 Operator» tugmasini bosing."];
    } catch (APIConnectionException $e) {
        $bot->log("Claude API bilan aloqa yo'q: " . $e->getMessage());
        return ['error' => "⚠️ Aloqa uzildi. Birozdan so'ng qayta urinib ko'ring."];
    }
    if ($response->stopReason === 'refusal') {
        return ['error' => "Kechirasiz, bu savolga javob bera olmayman. Operator yordam beradi — «👨‍💼 Operator» ni bosing."];
    }
    $text = '';
    foreach ($response->content as $block) {
        if ($block->type === 'text') {
            $text .= $block->text;
        }
    }
    return ['text' => trim($text)];
}

$CLAUDE ??= 'claude_request';

function ask_claude(int $uid, string $text): string
{
    global $CLAUDE;
    $result = ($CLAUDE)([...history($uid), ['role' => 'user', 'content' => $text]]);
    if (isset($result['error'])) {
        return $result['error'];
    }
    if (($result['text'] ?? '') === '') {
        return "Kechirasiz, javob tayyorlay olmadim. Savolni boshqacha yozib ko'ring.";
    }
    save_message($uid, 'user', $text);
    save_message($uid, 'assistant', $result['text']);
    return $result['text'];
}

/** Telegram xabari 4096 belgidan oshmasligi kerak */
function chunks(string $text, int $size = 4000): array
{
    return mb_str_split($text, $size) ?: [''];
}

$bot->command('start', function (Ctx $c) use ($db) {
    if (!$c->isPrivate()) {
        return;
    }
    $db->prepare('DELETE FROM operator_mode WHERE user_id = ?')->execute([$c->uid]);
    $c->reply('Assalomu alaykum, ' . ($c->from['first_name'] ?? '') . "! 👋\n"
        . "Men kompaniyamizning AI yordamchisiman. Narxlar, yetkazib berish, to'lov, kafolat — "
        . "istalgan savolingizni yozing.\n\nЗдравствуйте! Можете писать и на русском 🙂", menu());
});

$bot->command('clear', function (Ctx $c) use ($db) {
    if (!$c->isPrivate()) {
        return;
    }
    $db->prepare('DELETE FROM messages WHERE user_id = ?')->execute([$c->uid]);
    $c->reply('🧹 Suhbat tarixi tozalandi.');
});

$bot->command('stats', function (Ctx $c) use ($db, $bot) {
    if (!$bot->isAdmin($c->uid)) {
        return;
    }
    $users = $db->query('SELECT COUNT(DISTINCT user_id) FROM messages')->fetchColumn();
    $total = $db->query("SELECT COUNT(*) FROM messages WHERE role = 'user'")->fetchColumn();
    $q = $db->prepare("SELECT COUNT(*) FROM messages WHERE role = 'user' AND created_at LIKE ?");
    $q->execute([date('Y-m-d') . '%']);
    $today = $q->fetchColumn();
    $waiting = $db->query('SELECT COUNT(*) FROM operator_mode')->fetchColumn();
    $c->reply("📊 Mijozlar: $users\nSavollar: $total (bugun $today)\nOperatorda: $waiting");
});

$bot->text(OPERATOR_BTN, function (Ctx $c) use ($db, $bot) {
    if (!$c->isPrivate()) {
        return;
    }
    $db->prepare('INSERT OR IGNORE INTO operator_mode VALUES (?)')->execute([$c->uid]);
    $c->reply('👨‍💼 Operatorga ulandingiz. Savolingizni yozing — tez orada javob beradi.', menu(true));
    if ($op = $bot->cfg('operator_chat_id')) {
        $last = array_slice(history($c->uid), -6);
        $context = implode("\n", array_map(fn($m) => ($m['role'] === 'user' ? '👤 ' : '🤖 ') . mb_substr($m['content'], 0, 200), $last));
        $bot->send($op, "🔔 Yangi murojaat\n👤 " . $c->name() . ' (@' . ($c->from['username'] ?? '—') . ")\n#id{$c->uid}\n\n"
            . 'Oxirgi suhbat:' . "\n" . ($context ?: '—') . "\n\nJavob berish uchun mijoz xabariga Reply qiling.");
    }
});

$bot->text(BACK_BTN, function (Ctx $c) use ($db, $bot) {
    if (!$c->isPrivate()) {
        return;
    }
    $db->prepare('DELETE FROM operator_mode WHERE user_id = ?')->execute([$c->uid]);
    $c->reply('🤖 AI yordamchi yana xizmatingizda!', menu());
    if ($op = $bot->cfg('operator_chat_id')) {
        $bot->send($op, "✅ #id{$c->uid} suhbatni yakunladi.");
    }
});

// Operator javobi: operator chatida mijoz xabariga Reply qilinganda
$bot->message(
    fn(Ctx $c) => $bot->cfg('operator_chat_id') && (string)$c->chatId === (string)$bot->cfg('operator_chat_id') && isset($c->msg['reply_to_message']),
    function (Ctx $c) use ($bot) {
        $src = $c->msg['reply_to_message']['text'] ?? $c->msg['reply_to_message']['caption'] ?? '';
        if (!preg_match('/#id(\d+)/', $src, $m)) {
            return;
        }
        if ($bot->call('copyMessage', ['chat_id' => (int)$m[1], 'from_chat_id' => $c->chatId, 'message_id' => $c->msg['message_id']])) {
            $bot->call('setMessageReaction', ['chat_id' => $c->chatId, 'message_id' => $c->msg['message_id'],
                'reaction' => [['type' => 'emoji', 'emoji' => '👍']]]);
        } else {
            $c->reply('⚠️ Yetkazilmadi: ' . $bot->lastError);
        }
    }
);

$bot->message(fn(Ctx $c) => $c->isPrivate(), function (Ctx $c) use ($bot) {
    $uid = $c->uid;
    if (in_operator_mode($uid)) {
        $op = $bot->cfg('operator_chat_id');
        if (!$op) {
            $c->reply('Operator hozircha mavjud emas.');
            return;
        }
        $header = '👤 ' . $c->name() . " #id$uid";
        if ($c->text !== null) {
            $bot->send($op, "$header\n\n{$c->text}");
        } else {   // rasm, ovoz, fayl
            $bot->send($op, $header);
            $bot->call('copyMessage', ['chat_id' => $op, 'from_chat_id' => $c->chatId, 'message_id' => $c->msg['message_id'],
                'caption' => trim(($c->msg['caption'] ?? '') . "\n\n$header")]);
        }
        return;
    }
    if ($c->text === null) {
        $c->reply('Hozircha faqat matnli savollarga javob beraman ✍️');
        return;
    }
    $bot->call('sendChatAction', ['chat_id' => $c->chatId, 'action' => 'typing']);
    foreach (chunks(ask_claude($uid, $c->text)) as $part) {
        $c->reply($part, menu());
    }
});

$bot->run();
