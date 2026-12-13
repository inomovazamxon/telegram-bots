<?php
/*
 * Barcha botlar uchun umumiy kod: Telegram Bot API, holatlar (FSM), klaviaturalar,
 * webhook / polling / cron rejimlari. Tashqi kutubxonalar kerak emas.
 *
 * Bot papkasida:  php bot.php poll            — kompyuterda sinash (webhook kerak emas)
 *                 php bot.php setup <URL>     — hostingda webhook'ni ulash
 *                 php bot.php cron            — rejali ishlar (har daqiqada cron bilan)
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Tashkent');

final class Bot
{
    public PDO $db;
    public array $config;
    public ?string $lastError = null;
    public ?array $update = null;

    /** Sinovlar uchun: Telegram'ga so'rov o'rniga shu funksiya chaqiriladi */
    public static ?Closure $transport = null;

    private array $commands = [];
    private array $texts = [];
    private array $states = [];
    private array $callbacks = [];
    private array $matchers = [];
    private array $crons = [];
    private array $other = [];
    private ?Closure $before = null;

    public function __construct(public string $dir, array $defaults = [])
    {
        $file = $dir . '/config.php';
        $cfg = is_file($file) ? require $file : [];
        $this->config = array_replace(['token' => '', 'admin_ids' => [], 'parse_mode' => 'HTML'], $defaults, $cfg);
        $this->config['admin_ids'] = array_map('intval', (array)$this->config['admin_ids']);

        if (!is_dir($dir . '/data')) {
            mkdir($dir . '/data', 0750, true);
        }
        $this->db = new PDO('sqlite:' . $dir . '/data/bot.db', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS fsm (user_id INTEGER PRIMARY KEY, state TEXT, data TEXT)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT)');
    }

    public function cfg(string $key, $default = null)
    {
        return $this->config[$key] ?? $default;
    }

    public function isAdmin(int $uid): bool
    {
        return in_array($uid, $this->config['admin_ids'], true);
    }

    /* ───────────── Telegram Bot API ───────────── */

    /** API metodini chaqiradi. Xato bo'lsa null qaytaradi, sababi $lastError da. */
    public function call(string $method, array $params = []): mixed
    {
        $params = array_filter($params, fn($v) => $v !== null);
        if (self::$transport) {
            $res = (self::$transport)($method, $params);
            $this->lastError = is_array($res) && isset($res['__error']) ? $res['__error'] : null;
            return $this->lastError ? null : $res;
        }
        $hasFile = false;
        foreach ($params as $k => $v) {
            if ($v instanceof CURLStringFile || $v instanceof CURLFile) {
                $hasFile = true;
            } elseif (is_array($v)) {
                $params[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
        }
        $ch = curl_init('https://api.telegram.org/bot' . $this->config['token'] . '/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $hasFile ? $params : http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $method === 'getUpdates' ? 40 : 20,
        ]);
        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);
        $res = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($res) || empty($res['ok'])) {
            $this->lastError = $res['description'] ?? ($curlError ?: 'Telegram javob bermadi');
            $this->log("$method: {$this->lastError}");
            return null;
        }
        $this->lastError = null;
        return $res['result'];
    }

    public function send(int|string $chatId, string $text, ?array $markup = null, array $extra = []): ?array
    {
        return $this->call('sendMessage', $extra + [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $this->config['parse_mode'],
            'reply_markup' => $markup,
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    /** Hamma adminlarga xabar */
    public function notifyAdmins(string $text, ?array $markup = null): void
    {
        foreach ($this->config['admin_ids'] as $id) {
            $this->send($id, $text, $markup);
        }
    }

    public function log(string $line): void
    {
        @file_put_contents($this->dir . '/data/error.log', date('Y-m-d H:i:s') . " $line\n", FILE_APPEND);
    }

    /* ───────────── Holatlar (FSM) va kalit-qiymat ───────────── */

    public function getState(int $uid): array
    {
        $q = $this->db->prepare('SELECT state, data FROM fsm WHERE user_id = ?');
        $q->execute([$uid]);
        $row = $q->fetch();
        return [$row['state'] ?? null, $row ? (json_decode($row['data'] ?: '[]', true) ?: []) : []];
    }

    public function saveState(int $uid, ?string $state, array $data): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO fsm (user_id, state, data) VALUES (?, ?, ?)')
            ->execute([$uid, $state, json_encode($data, JSON_UNESCAPED_UNICODE)]);
    }

    public function kv(string $key, ?string $default = null): ?string
    {
        $q = $this->db->prepare('SELECT v FROM kv WHERE k = ?');
        $q->execute([$key]);
        $v = $q->fetchColumn();
        return $v === false ? $default : $v;
    }

    public function setKv(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->db->prepare('DELETE FROM kv WHERE k = ?')->execute([$key]);
        } else {
            $this->db->prepare('INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)')->execute([$key, $value]);
        }
    }

    /* ───────────── Ishlovchilarni ro'yxatga olish ───────────── */

    /** /buyruq */
    public function command(string $name, callable $fn): void { $this->commands[$name] = $fn; }
    /** Aniq matn (menyu tugmasi) */
    public function text(string $text, callable $fn): void { $this->texts[$text] = $fn; }
    /** Foydalanuvchi shu holatda bo'lganda kelgan xabar */
    public function state(string $state, callable $fn): void { $this->states[$state] = $fn; }
    /** Inline tugma: callback_data "prefix:arg1:arg2" */
    public function callback(string $prefix, callable $fn): void { $this->callbacks[$prefix] = $fn; }
    /** Shart bajarilsa ishlaydigan ishlovchi (oxirida tekshiriladi) */
    public function message(callable $when, callable $fn): void { $this->matchers[] = [$when, $fn]; }
    /** Boshqa yangilanish turlari: pre_checkout_query va h.k. */
    public function on(string $type, callable $fn): void { $this->other[$type] = $fn; }
    /** Har bir yangilanishdan oldin (masalan, muddati o'tgan ishlarni tekshirish) */
    public function before(callable $fn): void { $this->before = Closure::fromCallable($fn); }
    /** Rejali ish: cron (yoki polling) har safar chaqiradi */
    public function cron(callable $fn): void { $this->crons[] = $fn; }

    /* ───────────── Yangilanishni qayta ishlash ───────────── */

    public function handle(array $update): void
    {
        $this->update = $update;
        try {
            if ($this->before) {
                ($this->before)($this);
            }
            if (isset($update['message'])) {
                $this->handleMessage(new Ctx($this, $update['message']));
            } elseif (isset($update['callback_query'])) {
                $this->handleCallback(new Ctx($this, $update['callback_query']['message'] ?? [], $update['callback_query']));
            } else {
                foreach ($this->other as $type => $fn) {
                    if (isset($update[$type])) {
                        $fn($this, $update[$type]);
                    }
                }
            }
        } catch (Throwable $e) {
            $this->log('Xato: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    private function handleMessage(Ctx $c): void
    {
        $text = $c->text ?? '';
        if (str_starts_with($text, '/')) {
            $name = strtolower(explode('@', substr(strtok($text, ' '), 1))[0]);
            if (isset($this->commands[$name])) {
                ($this->commands[$name])($c, trim(substr($text, strlen(strtok($text, ' ')))));
                return;
            }
        }
        if ($text !== '' && isset($this->texts[$text])) {
            ($this->texts[$text])($c);
            return;
        }
        $state = $c->state();
        if ($state && isset($this->states[$state])) {
            ($this->states[$state])($c);
            return;
        }
        foreach ($this->matchers as [$when, $fn]) {
            if ($when($c)) {
                $fn($c);
                return;
            }
        }
    }

    private function handleCallback(Ctx $c): void
    {
        $parts = explode(':', (string)($c->cb['data'] ?? ''));
        $prefix = array_shift($parts);
        if (isset($this->callbacks[$prefix])) {
            ($this->callbacks[$prefix])($c, ...$parts);
        } else {
            $c->answer();
        }
    }

    public function runCron(): void
    {
        foreach ($this->crons as $fn) {
            try {
                $fn($this);
            } catch (Throwable $e) {
                $this->log('Cron xatosi: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            }
        }
    }

    public function secret(string $purpose): string
    {
        return substr(hash_hmac('sha256', $purpose, $this->config['token']), 0, 40);
    }

    /** Telegram webhook'ni ulaydi (CLI 'setup' va veb-installer ishlatadi) */
    public function setWebhook(string $url): bool
    {
        return (bool)$this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $this->secret('webhook'),
            'drop_pending_updates' => true,
            'allowed_updates' => ['message', 'callback_query', 'pre_checkout_query'],
        ]);
    }

    /* ───────────── Ishga tushirish ───────────── */

    public function run(): void
    {
        if (defined('BOT_TEST')) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            $this->runCli($GLOBALS['argv'] ?? []);
            return;
        }
        // Veb-so'rov: Telegram webhook yoki cron havolasi
        if (isset($_GET['cron'])) {
            if (!hash_equals($this->secret('cron'), (string)$_GET['cron'])) {
                http_response_code(403);
                exit;
            }
            $this->runCron();
            echo 'ok';
            return;
        }
        $header = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
        if (!hash_equals($this->secret('webhook'), $header)) {
            http_response_code(403);
            exit;
        }
        $update = json_decode(file_get_contents('php://input') ?: '', true);
        // Telegram'ga darhol javob qaytaramiz, ish fonda davom etadi
        http_response_code(200);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        if (is_array($update)) {
            $this->handle($update);
        }
    }

    private function runCli(array $argv): void
    {
        $cmd = $argv[1] ?? '';
        if (!$this->config['token']) {
            fwrite(STDERR, "config.php faylida token yozilmagan (config.example.php dan nusxa oling)\n");
            exit(1);
        }
        switch ($cmd) {
            case 'poll':
                $this->call('deleteWebhook');
                $me = $this->call('getMe');
                echo "✅ @{$me['username']} ishga tushdi (to'xtatish: Ctrl+C)\n";
                $offset = 0;
                $lastCron = 0;
                while (true) {
                    $updates = $this->call('getUpdates', ['offset' => $offset, 'timeout' => 10]) ?? [];
                    foreach ($updates as $u) {
                        $offset = $u['update_id'] + 1;
                        $this->handle($u);
                    }
                    if (time() - $lastCron >= 20) {
                        $this->runCron();
                        $lastCron = time();
                    }
                    if ($this->lastError) {
                        sleep(3);
                    }
                }
            case 'setup':
                $url = rtrim($argv[2] ?? '', '/');
                if (!str_starts_with($url, 'https://')) {
                    fwrite(STDERR, "Foydalanish: php bot.php setup https://saytingiz.uz/bots/shop/bot.php\n");
                    exit(1);
                }
                $ok = $this->setWebhook($url);
                echo $ok ? "✅ Webhook ulandi: $url\n" : "❌ Xato: {$this->lastError}\n";
                echo "\nCron uchun (har daqiqada) — quyidagilardan birini qo'ying:\n";
                echo "  php " . $this->dir . DIRECTORY_SEPARATOR . "bot.php cron\n";
                echo "  yoki havola: $url?cron=" . $this->secret('cron') . "\n";
                return;
            case 'cron':
                $this->runCron();
                return;
            case 'delete':
                echo $this->call('deleteWebhook') ? "Webhook o'chirildi\n" : "Xato: {$this->lastError}\n";
                return;
            default:
                echo "Foydalanish:\n  php bot.php poll           — kompyuterda ishga tushirish\n"
                    . "  php bot.php setup <URL>    — hostingda webhook ulash\n"
                    . "  php bot.php cron           — rejali ishlarni bajarish\n"
                    . "  php bot.php delete         — webhook'ni o'chirish\n";
        }
    }
}

/** Bitta xabar yoki tugma bosilishi konteksti */
final class Ctx
{
    public int $uid;
    public int|string $chatId;
    public ?string $text;
    public array $from;

    public function __construct(public Bot $bot, public array $msg, public ?array $cb = null)
    {
        $this->from = $cb['from'] ?? $msg['from'] ?? [];
        $this->uid = (int)($this->from['id'] ?? 0);
        $this->chatId = $msg['chat']['id'] ?? $this->uid;
        $this->text = $msg['text'] ?? null;
        if ($cb) {
            $this->text = null;
        }
    }

    public function chatType(): string { return $this->msg['chat']['type'] ?? 'private'; }
    public function isPrivate(): bool { return $this->chatType() === 'private'; }
    public function name(): string { return trim(($this->from['first_name'] ?? '') . ' ' . ($this->from['last_name'] ?? '')); }

    public function reply(string $text, ?array $markup = null, array $extra = []): ?array
    {
        return $this->bot->send($this->chatId, $text, $markup, $extra);
    }

    /** Tugma bosilganda Telegram'ga javob (soat belgisi yo'qoladi) */
    public function answer(string $text = '', bool $alert = false): void
    {
        if ($this->cb) {
            $this->bot->call('answerCallbackQuery', ['callback_query_id' => $this->cb['id'],
                'text' => $text ?: null, 'show_alert' => $alert ?: null]);
        }
    }

    /** Tugmali xabarni tahrirlaydi. Rasmli xabar bo'lsa — yangisini yuboradi. */
    public function edit(string $text, ?array $markup = null): void
    {
        if (!isset($this->msg['message_id']) || !isset($this->msg['text'])) {
            $this->reply($text, $markup);
            return;
        }
        $this->bot->call('editMessageText', [
            'chat_id' => $this->chatId, 'message_id' => $this->msg['message_id'], 'text' => $text,
            'parse_mode' => $this->bot->config['parse_mode'], 'reply_markup' => $markup,
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    public function removeButtons(): void
    {
        if (isset($this->msg['message_id'])) {
            $this->bot->call('editMessageReplyMarkup', ['chat_id' => $this->chatId, 'message_id' => $this->msg['message_id']]);
        }
    }

    /** Tahrirlangan xabar matnini HTML ko'rinishida qaytaradi (qalin/kursiv saqlanadi) */
    public function htmlText(): string
    {
        return entities_to_html($this->msg['text'] ?? '', $this->msg['entities'] ?? []);
    }

    public function state(): ?string { return $this->bot->getState($this->uid)[0]; }
    public function data(): array { return $this->bot->getState($this->uid)[1]; }
    public function get(string $key, $default = null) { return $this->data()[$key] ?? $default; }

    public function setState(?string $state): void
    {
        $this->bot->saveState($this->uid, $state, $this->data());
    }

    public function update(array $values): void
    {
        [$state, $data] = $this->bot->getState($this->uid);
        $this->bot->saveState($this->uid, $state, array_replace($data, $values));
    }

    public function clear(): void
    {
        $this->bot->db->prepare('DELETE FROM fsm WHERE user_id = ?')->execute([$this->uid]);
    }
}

/* ───────────── Klaviaturalar ───────────── */

/** Tugmalarni qatorlarga bo'ladi: sizes = [2] → har qatorda 2 ta; [1, 2] → 1, keyin 2 tadan */
function kb_rows(array $buttons, array $sizes): array
{
    $sizes = $sizes ?: [8];
    $rows = [];
    $i = 0;
    while ($buttons) {
        $n = $sizes[min($i++, count($sizes) - 1)];
        $rows[] = array_splice($buttons, 0, max(1, $n));
    }
    return $rows;
}

/** Inline tugmalar: [matn, callback_data] yoki ['text' => .., 'url' => ..] */
function ikb(array $buttons, int ...$sizes): array
{
    $buttons = array_map(fn($b) => isset($b['text']) ? $b : ['text' => $b[0], 'callback_data' => (string)$b[1]], $buttons);
    return ['inline_keyboard' => kb_rows($buttons, $sizes)];
}

/** Pastki menyu tugmalari: matn yoki ['text' => .., 'request_contact' => true] */
function rkb(array $buttons, int ...$sizes): array
{
    $buttons = array_map(fn($b) => is_array($b) ? $b : ['text' => $b], $buttons);
    return ['keyboard' => kb_rows($buttons, $sizes), 'resize_keyboard' => true];
}

/** Bir martalik tugma (telefon yoki joylashuv so'rash) */
function rkb_once(array $button): array
{
    return ['keyboard' => [[$button]], 'resize_keyboard' => true, 'one_time_keyboard' => true];
}

function kb_remove(): array
{
    return ['remove_keyboard' => true];
}

/* ───────────── Yordamchilar ───────────── */

function h(string $s): string
{
    return htmlspecialchars($s, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
}

function money(int|float $n): string
{
    return number_format((float)$n, 0, '', ' ') . " so'm";
}

/** Telegram entities (UTF-16 offsetlar) ni HTML ga aylantiradi */
function entities_to_html(string $text, array $entities): string
{
    if (!$entities) {
        return h($text);
    }
    $u16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    $piece = fn(int $from, int $len) => mb_convert_encoding(substr($u16, $from * 2, $len * 2), 'UTF-8', 'UTF-16LE');
    $tags = ['bold' => 'b', 'italic' => 'i', 'underline' => 'u', 'strikethrough' => 's', 'code' => 'code', 'pre' => 'pre'];
    $out = '';
    $pos = 0;
    usort($entities, fn($a, $b) => $a['offset'] <=> $b['offset']);
    foreach ($entities as $e) {
        if ($e['offset'] < $pos) {
            continue; // ichma-ich formatlash — soddalik uchun tashlab ketiladi
        }
        $out .= h($piece($pos, $e['offset'] - $pos));
        $inner = h($piece($e['offset'], $e['length']));
        if (isset($tags[$e['type']])) {
            $t = $tags[$e['type']];
            $inner = "<$t>$inner</$t>";
        } elseif ($e['type'] === 'text_link') {
            $inner = '<a href="' . h($e['url']) . "\">$inner</a>";
        }
        $out .= $inner;
        $pos = $e['offset'] + $e['length'];
    }
    return $out . h($piece($pos, intdiv(strlen($u16), 2) - $pos));
}
