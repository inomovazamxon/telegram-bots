<?php
/*
 * Food Bot — kafe uchun yetkazib berish boti.
 *
 *  • Menyu: bo'lim → taom → miqdor
 *  • Savat va buyurtma
 *  • Geolokatsiya bo'yicha masofa va yetkazish narxi avtomatik hisoblanadi
 *  • Buyurtma kuryerlar guruhiga xarita bilan yuboriladi:
 *      «✅ Qabul qildim» → mijozga «kuryer yo'lda», «📦 Yetkazildi» → yakunlanadi
 *  • Kunlik hisobot adminlarga avtomatik (cron) va /report buyrug'i
 */
require_once __DIR__ . '/../lib/telegram.php';

$bot = new Bot(__DIR__, [
    'cafe_name' => 'Lazzat Kafe', 'courier_chat_id' => 0,
    'cafe_lat' => 41.311081, 'cafe_lon' => 69.240562,
    'delivery_base' => 8000, 'delivery_per_km' => 2000, 'delivery_max_km' => 15, 'report_hour' => 23,
]);
$db = $bot->db;

/* ───────────── Menyu — o'zingizga moslang: id => [bo'lim, nomi, narx] ───────────── */
const MENU = [
    1 => ['🍔 Burgerlar', 'Klassik burger', 32000],
    2 => ['🍔 Burgerlar', 'Cheeseburger', 36000],
    3 => ['🍔 Burgerlar', 'Dabl burger', 48000],
    4 => ['🍕 Pitsa', 'Margarita', 65000],
    5 => ['🍕 Pitsa', 'Pepperoni', 79000],
    6 => ['🍕 Pitsa', "To'rt pishloq", 85000],
    7 => ['🌯 Lavash', 'Tovuqli lavash', 28000],
    8 => ['🌯 Lavash', "Go'shtli lavash", 34000],
    9 => ['🥤 Ichimliklar', 'Coca-Cola 0.5', 9000],
    10 => ['🥤 Ichimliklar', 'Limonad', 15000],
];
$CATEGORIES = array_values(array_unique(array_column(MENU, 0)));
const STATUS = ['new' => '🆕 Yangi', 'taken' => "🚚 Kuryer yo'lda", 'done' => '✅ Yetkazildi'];

$db->exec("
CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY, user_id INTEGER, phone TEXT, items TEXT, food_sum INTEGER,
    delivery INTEGER, distance REAL, lat REAL, lon REAL, status TEXT DEFAULT 'new', courier TEXT, courier_id INTEGER, created_at TEXT);
CREATE TABLE IF NOT EXISTS cart (user_id INTEGER, item_id INTEGER, qty INTEGER, PRIMARY KEY (user_id, item_id));
");

/** Ikki nuqta orasidagi masofa (Haversine formulasi), km */
function distance_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
    return 2 * 6371 * asin(sqrt($a));
}

function cart(int $uid): array
{
    global $db;
    $q = $db->prepare('SELECT item_id, qty FROM cart WHERE user_id = ?');
    $q->execute([$uid]);
    return array_filter($q->fetchAll(PDO::FETCH_KEY_PAIR), fn($qty, $id) => isset(MENU[$id]), ARRAY_FILTER_USE_BOTH);
}

function cart_total(int $uid): int
{
    $sum = 0;
    foreach (cart($uid) as $id => $qty) {
        $sum += MENU[$id][2] * $qty;
    }
    return $sum;
}

function cart_text(int $uid): string
{
    $lines = [];
    foreach (cart($uid) as $id => $qty) {
        $lines[] = '• ' . MENU[$id][1] . " × $qty = " . money(MENU[$id][2] * $qty);
    }
    return implode("\n", $lines);
}

function main_menu(): array
{
    return rkb(['🍽 Menyu', '🧺 Savat', '📦 Buyurtmalarim', 'ℹ️ Biz haqimizda'], 2);
}

$bot->command('start', function (Ctx $c) use ($bot) {
    $c->clear();
    $c->reply('Xush kelibsiz! 🍔 <b>' . h($bot->cfg('cafe_name')) . "</b> — issiq taomlar uyingizgacha.", main_menu());
});

$bot->text('ℹ️ Biz haqimizda', function (Ctx $c) use ($bot) {
    $c->reply('🍔 ' . h($bot->cfg('cafe_name')) . "\n🕙 Har kuni 10:00 – 23:00\n🚚 Yetkazish: " . money($bot->cfg('delivery_base'))
        . ' + ' . money($bot->cfg('delivery_per_km')) . '/km, ' . $bot->cfg('delivery_max_km') . ' km gacha');
    $bot->call('sendLocation', ['chat_id' => $c->chatId, 'latitude' => $bot->cfg('cafe_lat'), 'longitude' => $bot->cfg('cafe_lon')]);
});

$bot->text('🍽 Menyu', function (Ctx $c) use ($CATEGORIES) {
    $buttons = [];
    foreach ($CATEGORIES as $i => $cat) {
        $buttons[] = [$cat, "c:$i"];
    }
    $c->reply('Nima buyurtma qilamiz?', ikb($buttons, 2));
});

$bot->callback('c', function (Ctx $c, string $i) use ($CATEGORIES) {
    $cat = $CATEGORIES[(int)$i] ?? null;
    if ($cat === null) {
        $c->answer();
        return;
    }
    $buttons = [];
    foreach (MENU as $id => [$category, $name, $price]) {
        if ($category === $cat) {
            $buttons[] = ["$name — " . money($price), "i:$id"];
        }
    }
    $c->edit("$cat:", ikb($buttons, 1));
    $c->answer();
});

$bot->callback('i', function (Ctx $c, string $id) {
    if (!isset(MENU[(int)$id])) {
        $c->answer();
        return;
    }
    [, $name, $price] = MENU[(int)$id];
    $buttons = array_map(fn($n) => [(string)$n, "q:$id:$n"], range(1, 5));
    $c->edit('<b>' . h($name) . '</b> — ' . money($price) . "\nNechta?", ikb($buttons, 5));
    $c->answer();
});

$bot->callback('q', function (Ctx $c, string $id, string $n) use ($db) {
    $id = (int)$id;
    $n = max(1, min(20, (int)$n));
    if (!isset(MENU[$id])) {
        $c->answer();
        return;
    }
    $db->prepare('INSERT INTO cart (user_id, item_id, qty) VALUES (?, ?, ?)
                  ON CONFLICT(user_id, item_id) DO UPDATE SET qty = qty + excluded.qty')->execute([$c->uid, $id, $n]);
    $c->edit('✅ ' . h(MENU[$id][1]) . " × $n savatga qo'shildi.\nSavatda: " . money(cart_total($c->uid)));
    $c->answer();
});

$bot->text('🧺 Savat', function (Ctx $c) {
    if (!cart($c->uid)) {
        $c->reply("🧺 Savat bo'sh. «🍽 Menyu» dan tanlang.");
        return;
    }
    $c->reply("🧺 <b>Savat</b>\n\n" . cart_text($c->uid) . "\n\n<b>Jami: " . money(cart_total($c->uid)) . '</b>',
        ikb([['🗑 Tozalash', 'clear'], ['🚀 Buyurtma berish', 'order']]));
});

$bot->callback('clear', function (Ctx $c) use ($db) {
    $db->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$c->uid]);
    $c->edit('🗑 Savat tozalandi.');
    $c->answer();
});

$bot->callback('order', function (Ctx $c) {
    if (!cart($c->uid)) {
        $c->answer("Savat bo'sh", true);
        return;
    }
    $c->update([]);
    $c->setState('order.location');
    $c->reply('📍 Joylashuvingizni yuboring — yetkazish narxini hisoblayman:',
        rkb_once(['text' => '📍 Joylashuvni yuborish', 'request_location' => true]));
    $c->answer();
});

$bot->state('order.location', function (Ctx $c) use ($bot) {
    if (!isset($c->msg['location'])) {
        $c->reply('Iltimos, «📍 Joylashuvni yuborish» tugmasini bosing.');
        return;
    }
    $lat = (float)$c->msg['location']['latitude'];
    $lon = (float)$c->msg['location']['longitude'];
    $km = distance_km((float)$bot->cfg('cafe_lat'), (float)$bot->cfg('cafe_lon'), $lat, $lon);
    $max = (float)$bot->cfg('delivery_max_km');
    if ($km > $max) {
        $c->clear();
        $c->reply('😔 Kechirasiz, ' . number_format($km, 1) . " km — biz $max km gacha yetkazamiz.", main_menu());
        return;
    }
    $fee = (int)$bot->cfg('delivery_base') + (int)round($km) * (int)$bot->cfg('delivery_per_km');
    $c->update(['lat' => $lat, 'lon' => $lon, 'km' => round($km, 1), 'fee' => $fee]);
    $c->setState('order.phone');
    $c->reply('🚚 Masofa: ' . number_format($km, 1) . ' km — yetkazish ' . money($fee) . "\n\nTelefon raqamingizni yuboring:",
        rkb_once(['text' => '📱 Raqamni yuborish', 'request_contact' => true]));
});

$bot->state('order.phone', function (Ctx $c) {
    $phone = $c->msg['contact']['phone_number'] ?? trim($c->text ?? '');
    if ($phone === '') {
        $c->reply('Telefon raqamingizni yuboring:');
        return;
    }
    $c->update(['phone' => $phone]);
    $d = $c->data();
    $c->setState('order.confirm');
    $c->reply("Ma'lumotlar qabul qilindi.", kb_remove());
    $c->reply("📋 <b>Buyurtma</b>\n\n" . h(cart_text($c->uid)) . "\n\n🍽 Taomlar: " . money(cart_total($c->uid))
        . "\n🚚 Yetkazish ({$d['km']} km): " . money($d['fee']) . "\n<b>💰 Jami: " . money(cart_total($c->uid) + $d['fee'])
        . "</b>\n📱 " . h($phone) . "\n\nTo'lov — kuryerga naqd yoki karta orqali.",
        ikb([['✅ Tasdiqlash', 'confirm'], ['❌ Bekor qilish', 'cancel']]));
});

$bot->callback('cancel', function (Ctx $c) {
    if ($c->state() !== 'order.confirm') {
        $c->answer();
        return;
    }
    $c->clear();
    $c->edit('❌ Buyurtma bekor qilindi.');
    $c->reply('Menyu:', main_menu());
    $c->answer();
});

$bot->callback('confirm', function (Ctx $c) use ($db, $bot) {
    if ($c->state() !== 'order.confirm' || !cart($c->uid)) {
        $c->answer('Bu buyurtma allaqachon yuborilgan', true);
        return;
    }
    $d = $c->data();
    $c->clear();
    $uid = $c->uid;
    $items = cart_text($uid);
    $food = cart_total($uid);
    $db->prepare('INSERT INTO orders (user_id, phone, items, food_sum, delivery, distance, lat, lon, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $d['phone'], $items, $food, $d['fee'], $d['km'], $d['lat'], $d['lon'], date('Y-m-d\TH:i')]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$uid]);
    $c->edit("✅ Buyurtma #$orderId qabul qilindi! Kuryer tayinlanishi bilan xabar beraman.");
    $c->reply('Rahmat! 🙏', main_menu());
    $c->answer();

    $target = $bot->cfg('courier_chat_id') ?: ($bot->config['admin_ids'][0] ?? 0);
    if ($target) {
        $bot->call('sendLocation', ['chat_id' => $target, 'latitude' => $d['lat'], 'longitude' => $d['lon']]);
        $bot->send($target, "🆕 <b>Buyurtma #$orderId</b>\n\n" . h($items) . "\n\n💰 Jami: " . money($food + $d['fee'])
            . ' (yetkazish ' . money($d['fee']) . ")\n📍 {$d['km']} km\n📱 " . h($d['phone']),
            ikb([['✅ Qabul qildim', "cr:$orderId:take"]]));
    }
});

$bot->callback('cr', function (Ctx $c, string $orderId, string $action) use ($db, $bot) {
    $q = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $q->execute([(int)$orderId]);
    $o = $q->fetch();
    if (!$o) {
        $c->answer('Buyurtma topilmadi', true);
        return;
    }
    $courier = $c->name() ?: 'Kuryer';
    if ($action === 'take') {
        // Ikki kuryer bir vaqtda bossa — faqat bittasi oladi
        $take = $db->prepare("UPDATE orders SET status = 'taken', courier = ?, courier_id = ? WHERE id = ? AND status = 'new'");
        $take->execute([$courier, $c->uid, $o['id']]);
        if ($take->rowCount() === 0) {
            $c->answer('Bu buyurtmani ' . ($o['courier'] ?? 'boshqa kuryer') . ' olgan', true);
            return;
        }
        $c->edit($c->htmlText() . "\n\n🚚 Kuryer: <b>" . h($courier) . '</b>', ikb([['📦 Yetkazildi', "cr:{$o['id']}:done"]]));
        $bot->send($o['user_id'], "🚚 Buyurtma #{$o['id']} yo'lda! Kuryer: " . h($courier));
    } else {
        if ((int)$o['courier_id'] !== $c->uid) {
            $c->answer('Faqat buyurtmani olgan kuryer yakunlay oladi', true);
            return;
        }
        if ($o['status'] === 'done') {
            $c->answer();
            return;
        }
        $db->prepare("UPDATE orders SET status = 'done' WHERE id = ?")->execute([$o['id']]);
        $c->edit($c->htmlText() . "\n✅ Yetkazildi");
        $bot->send($o['user_id'], "✅ Buyurtma #{$o['id']} yetkazildi. Yoqimli ishtaha! 😋");
    }
    $c->answer();
});

$bot->text('📦 Buyurtmalarim', function (Ctx $c) use ($db) {
    $q = $db->prepare('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 5');
    $q->execute([$c->uid]);
    $rows = $q->fetchAll();
    if (!$rows) {
        $c->reply('Hali buyurtma bermagansiz.');
        return;
    }
    $c->reply(implode("\n\n", array_map(fn($o) => "<b>#{$o['id']}</b> — " . money($o['food_sum'] + $o['delivery']) . "\n" . STATUS[$o['status']], $rows)));
});

/* ───────────── Kunlik hisobot ───────────── */
function report_text(string $day): string
{
    global $db;
    $q = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(food_sum), 0) AS food, COALESCE(SUM(delivery), 0) AS dlv,
                              COALESCE(AVG(distance), 0) AS km, COALESCE(SUM(status = 'done'), 0) AS done
                       FROM orders WHERE created_at LIKE ?");
    $q->execute(["$day%"]);
    $r = $q->fetch();
    $q = $db->prepare('SELECT courier, COUNT(*) AS n FROM orders WHERE created_at LIKE ? AND courier IS NOT NULL GROUP BY courier');
    $q->execute(["$day%"]);
    $couriers = implode("\n", array_map(fn($c) => '  • ' . h($c['courier']) . ": {$c['n']} ta", $q->fetchAll())) ?: '  —';
    return "📊 <b>Hisobot: $day</b>\n\nBuyurtmalar: {$r['n']} ta (yetkazilgan: {$r['done']})\n"
        . 'Taomlar: ' . money($r['food']) . "\nYetkazish: " . money($r['dlv']) . "\n"
        . '<b>Jami tushum: ' . money($r['food'] + $r['dlv']) . "</b>\nO'rtacha masofa: " . number_format((float)$r['km'], 1)
        . " km\n\nKuryerlar:\n$couriers";
}

$bot->command('report', function (Ctx $c) use ($bot) {
    if ($bot->isAdmin($c->uid)) {
        $c->reply(report_text(date('Y-m-d')));
    }
});

$bot->cron(function (Bot $bot) {
    $today = date('Y-m-d');
    if ((int)date('G') >= (int)$bot->cfg('report_hour') && $bot->kv('report_sent') !== $today) {
        $bot->setKv('report_sent', $today);
        $bot->notifyAdmins(report_text($today));
    }
});

$bot->run();
