<?php
/*
 * Shop Bot — Telegram onlayn do'kon.
 *
 *  • Katalog: bo'limlar → mahsulotlar → mahsulot kartochkasi
 *  • Savat: miqdorni o'zgartirish, tozalash
 *  • Buyurtma: ism, telefon (kontakt tugmasi), manzil
 *  • To'lov: Telegram Payments (Click / Payme) yoki naqd
 *  • Admin: yangi buyurtma xabari, holatni o'zgartirish (mijozga xabar boradi),
 *           /admin statistika, /add yangi mahsulot qo'shish
 */
require_once __DIR__ . '/../lib/telegram.php';

$bot = new Bot(__DIR__, ['payment_token' => '', 'shop_phone' => '+998 90 123 45 67']);
$db = $bot->db;

const STATUSES = [
    'new' => '🆕 Yangi',
    'accepted' => '✅ Qabul qilindi',
    'shipping' => "🚚 Yo'lda",
    'done' => '📦 Yetkazildi',
    'canceled' => '❌ Bekor qilindi',
];

$db->exec("
CREATE TABLE IF NOT EXISTS categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY, category_id INTEGER, name TEXT,
    description TEXT, price INTEGER, photo TEXT);
CREATE TABLE IF NOT EXISTS cart (user_id INTEGER, product_id INTEGER, qty INTEGER, PRIMARY KEY (user_id, product_id));
CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, phone TEXT, address TEXT,
    items TEXT, total INTEGER, payment TEXT, paid INTEGER DEFAULT 0, status TEXT DEFAULT 'new', created_at TEXT);
");

if (!$db->query('SELECT 1 FROM categories')->fetch()) {
    // Namuna mahsulotlar
    $db->exec("INSERT INTO categories (id, name) VALUES (1, '👟 Oyoq kiyim'), (2, '👕 Kiyim'), (3, '🎒 Aksessuarlar')");
    $ins = $db->prepare('INSERT INTO products (category_id, name, description, price) VALUES (?, ?, ?, ?)');
    foreach ([
        [1, 'Krossovka Nike Air', "Yengil va qulay, 40–45 o'lchamlar", 450000],
        [1, 'Klassik tufli', 'Tabiiy charm, qora rang', 380000],
        [2, 'Futbolka Basic', '100% paxta, 5 xil rang', 89000],
        [2, 'Hudi Oversize', 'Issiq, ichi junli', 245000],
        [3, 'Ryukzak Urban', "Noutbuk uchun bo'limi bor, 25 L", 199000],
        [3, 'Kepka', "Sozlanadigan o'lcham", 59000],
    ] as $p) {
        $ins->execute($p);
    }
}

function cart_items(int $uid): array
{
    global $db;
    $q = $db->prepare('SELECT p.id, p.name, p.price, c.qty FROM cart c JOIN products p ON p.id = c.product_id WHERE c.user_id = ?');
    $q->execute([$uid]);
    return $q->fetchAll();
}

function cart_total(array $items): int
{
    return array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $items));
}

function main_menu(): array
{
    return rkb(['🛍 Katalog', '🧺 Savat', '📦 Buyurtmalarim', '☎️ Aloqa'], 2);
}

function cart_view(int $uid): array
{
    $items = cart_items($uid);
    if (!$items) {
        return ["🧺 Savatingiz bo'sh.", null];
    }
    $lines = array_map(fn($i) => '• ' . h($i['name']) . " × {$i['qty']} = " . money($i['price'] * $i['qty']), $items);
    $text = "🧺 <b>Savat</b>\n\n" . implode("\n", $lines) . "\n\n<b>Jami: " . money(cart_total($items)) . '</b>';
    $buttons = [];
    foreach ($items as $i) {
        $buttons[] = ['➖', "cart:dec:{$i['id']}"];
        $buttons[] = [mb_substr($i['name'], 0, 18) . " ({$i['qty']})", 'cart:noop'];
        $buttons[] = ['➕', "cart:inc:{$i['id']}"];
    }
    $buttons[] = ['🗑 Tozalash', 'cart:clear'];
    $buttons[] = ['✅ Rasmiylashtirish', 'cart:checkout'];
    return [$text, ikb($buttons, ...array_merge(array_fill(0, count($items), 3), [2]))];
}

function status_kb(int $orderId): array
{
    $buttons = [];
    foreach (STATUSES as $key => $label) {
        if ($key !== 'new') {
            $buttons[] = [$label, "st:$orderId:$key"];
        }
    }
    return ikb($buttons, 2);
}

/* ───────────── Foydalanuvchi ───────────── */

$bot->command('start', function (Ctx $c) {
    $c->clear();
    $c->reply('Assalomu alaykum, ' . h($c->from['first_name'] ?? '') . "! 👋\nDo'konimizga xush kelibsiz. Quyidagi menyudan tanlang:", main_menu());
});

$bot->text('🛍 Katalog', function (Ctx $c) use ($db) {
    $buttons = array_map(fn($r) => [$r['name'], "cat:{$r['id']}"], $db->query('SELECT * FROM categories')->fetchAll());
    $c->reply("Bo'limni tanlang:", ikb($buttons, 1));
});

$bot->callback('cat', function (Ctx $c, string $id) use ($db) {
    $q = $db->prepare('SELECT * FROM products WHERE category_id = ?');
    $q->execute([(int)$id]);
    $buttons = array_map(fn($p) => ["{$p['name']} — " . money($p['price']), "prod:{$p['id']}"], $q->fetchAll());
    $c->edit('Mahsulotni tanlang:', ikb($buttons, 1));
    $c->answer();
});

$bot->callback('prod', function (Ctx $c, string $id) use ($db, $bot) {
    $q = $db->prepare('SELECT * FROM products WHERE id = ?');
    $q->execute([(int)$id]);
    $p = $q->fetch();
    if (!$p) {
        $c->answer('Mahsulot topilmadi', true);
        return;
    }
    $text = '<b>' . h($p['name']) . "</b>\n\n" . h($p['description']) . "\n\n💰 Narxi: <b>" . money($p['price']) . '</b>';
    $kb = ikb([["🧺 Savatga qo'shish", "cart:add:{$p['id']}"], ['⬅️ Orqaga', "cat:{$p['category_id']}"]], 1);
    if ($p['photo']) {
        $bot->call('sendPhoto', ['chat_id' => $c->chatId, 'photo' => $p['photo'], 'caption' => $text,
            'parse_mode' => 'HTML', 'reply_markup' => $kb]);
    } else {
        $c->reply($text, $kb);
    }
    $c->answer();
});

$bot->callback('cart', function (Ctx $c, string $action, string $id = '0') use ($db) {
    $uid = $c->uid;
    switch ($action) {
        case 'add':
            $db->prepare('INSERT INTO cart (user_id, product_id, qty) VALUES (?, ?, 1)
                          ON CONFLICT(user_id, product_id) DO UPDATE SET qty = qty + 1')->execute([$uid, (int)$id]);
            $c->answer("✅ Savatga qo'shildi");
            return;
        case 'noop':
            $c->answer();
            return;
        case 'checkout':
            if (!cart_items($uid)) {
                $c->answer("Savat bo'sh", true);
                return;
            }
            $c->update([]);
            $c->setState('checkout.name');
            $c->reply('Ismingizni kiriting:', kb_remove());
            $c->answer();
            return;
        case 'clear':
            $db->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$uid]);
            break;
        default: // inc | dec
            $db->prepare('UPDATE cart SET qty = qty + ? WHERE user_id = ? AND product_id = ?')
                ->execute([$action === 'inc' ? 1 : -1, $uid, (int)$id]);
            $db->exec('DELETE FROM cart WHERE qty <= 0');
    }
    [$text, $kb] = cart_view($uid);
    $c->edit($text, $kb);
    $c->answer();
});

$bot->text('🧺 Savat', function (Ctx $c) {
    [$text, $kb] = cart_view($c->uid);
    $c->reply($text, $kb);
});

/* ── Buyurtmani rasmiylashtirish ── */

$bot->state('checkout.name', function (Ctx $c) {
    if ($c->text === null || $c->text === '') {
        $c->reply('Ismingizni matn bilan yozing:');
        return;
    }
    $c->update(['name' => trim($c->text)]);
    $c->setState('checkout.phone');
    $c->reply('Telefon raqamingizni yuboring:', rkb_once(['text' => '📱 Raqamni yuborish', 'request_contact' => true]));
});

$bot->state('checkout.phone', function (Ctx $c) {
    $phone = $c->msg['contact']['phone_number'] ?? trim($c->text ?? '');
    if ($phone === '') {
        $c->reply('Telefon raqamingizni yuboring:');
        return;
    }
    $c->update(['phone' => $phone]);
    $c->setState('checkout.address');
    $c->reply("Yetkazib berish manzilini yozing (shahar, ko'cha, uy):", kb_remove());
});

$bot->state('checkout.address', function (Ctx $c) use ($bot) {
    if ($c->text === null || $c->text === '') {
        $c->reply('Manzilni matn bilan yozing:');
        return;
    }
    $c->update(['address' => trim($c->text)]);
    $d = $c->data();
    $items = cart_items($c->uid);
    $lines = implode("\n", array_map(fn($i) => '• ' . h($i['name']) . " × {$i['qty']}", $items));
    $buttons = [];
    if ($bot->cfg('payment_token')) {
        $buttons[] = ["💳 Onlayn to'lash", 'pay:card'];
    }
    $buttons[] = ['💵 Naqd (yetkazganda)', 'pay:cash'];
    $c->setState('checkout.payment');
    $c->reply("📋 <b>Buyurtmangiz</b>\n\n$lines\n\n👤 " . h($d['name']) . "\n📱 " . h($d['phone']) . "\n📍 " . h($d['address'])
        . "\n\n<b>Jami: " . money(cart_total($items)) . "</b>\n\nTo'lov usulini tanlang:", ikb($buttons, 1));
});

$bot->callback('pay', function (Ctx $c, string $method) use ($bot, $db) {
    if ($c->state() !== 'checkout.payment') {
        $c->answer('Bu buyurtma allaqachon rasmiylashtirilgan', true);
        return;
    }
    $d = $c->data();
    $uid = $c->uid;
    $items = cart_items($uid);
    if (!$items) {
        $c->clear();
        $c->answer("Savat bo'sh", true);
        return;
    }
    $total = cart_total($items);
    $itemsText = implode("\n", array_map(fn($i) => "• {$i['name']} × {$i['qty']} = " . money($i['price'] * $i['qty']), $items));
    $db->prepare('INSERT INTO orders (user_id, name, phone, address, items, total, payment, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $d['name'], $d['phone'], $d['address'], $itemsText, $total, $method, date('Y-m-d\TH:i')]);
    $orderId = (int)$db->lastInsertId();
    $db->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$uid]);
    $c->clear();
    $c->removeButtons();

    if ($method === 'card' && $bot->cfg('payment_token')) {
        // Telegram Payments: summa tiyinda yuboriladi (so'm × 100)
        $bot->call('sendInvoice', [
            'chat_id' => $uid,
            'title' => "Buyurtma #$orderId",
            'description' => count($items) . ' xil mahsulot',
            'payload' => "order:$orderId",
            'provider_token' => $bot->cfg('payment_token'),
            'currency' => 'UZS',
            'prices' => [['label' => "Buyurtma #$orderId", 'amount' => $total * 100]],
        ]);
    } else {
        $c->reply("✅ Buyurtma #$orderId qabul qilindi! Operator tez orada bog'lanadi.", main_menu());
    }
    notify_admins_order($orderId);
    $c->answer();
});

$bot->on('pre_checkout_query', function (Bot $bot, array $q) {
    $bot->call('answerPreCheckoutQuery', ['pre_checkout_query_id' => $q['id'], 'ok' => true]);
});

$bot->message(fn(Ctx $c) => isset($c->msg['successful_payment']), function (Ctx $c) use ($db, $bot) {
    $orderId = (int)explode(':', $c->msg['successful_payment']['invoice_payload'])[1];
    $db->prepare('UPDATE orders SET paid = 1 WHERE id = ?')->execute([$orderId]);
    $c->reply("💳 To'lov qabul qilindi! Buyurtma #$orderId tayyorlanmoqda.", main_menu());
    $bot->notifyAdmins("💳 Buyurtma #$orderId onlayn to'landi.");
});

function notify_admins_order(int $orderId): void
{
    global $db, $bot;
    $q = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $q->execute([$orderId]);
    $o = $q->fetch();
    $pay = $o['payment'] === 'card' ? '💳 Onlayn' : '💵 Naqd';
    $text = "🆕 <b>Yangi buyurtma #{$o['id']}</b>\n\n" . h($o['items']) . "\n\n<b>Jami: " . money($o['total'])
        . "</b> ($pay)\n👤 " . h($o['name']) . "\n📱 " . h($o['phone']) . "\n📍 " . h($o['address']);
    $bot->notifyAdmins($text, status_kb($orderId));
}

$bot->text('📦 Buyurtmalarim', function (Ctx $c) use ($db) {
    $q = $db->prepare('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 5');
    $q->execute([$c->uid]);
    $rows = $q->fetchAll();
    if (!$rows) {
        $c->reply("Sizda hali buyurtmalar yo'q.");
        return;
    }
    $parts = array_map(fn($o) => "<b>#{$o['id']}</b> — " . money($o['total']) . "\n" . STATUSES[$o['status']]
        . ($o['paid'] ? " · 💳 to‘langan" : '') . "\n<i>" . str_replace('T', ' ', $o['created_at']) . '</i>', $rows);
    $c->reply("📦 <b>Oxirgi buyurtmalaringiz</b>\n\n" . implode("\n\n", $parts));
});

$bot->text('☎️ Aloqa', function (Ctx $c) use ($bot) {
    $c->reply('☎️ Telefon: ' . h($bot->cfg('shop_phone')) . "\n🕘 Ish vaqti: 09:00 – 21:00");
});

/* ───────────── Admin ───────────── */

$bot->callback('st', function (Ctx $c, string $orderId, string $status) use ($bot, $db) {
    if (!$bot->isAdmin($c->uid)) {
        $c->answer("Ruxsat yo'q", true);
        return;
    }
    if (!isset(STATUSES[$status])) {
        $c->answer();
        return;
    }
    $q = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $q->execute([(int)$orderId]);
    $o = $q->fetch();
    if (!$o) {
        $c->answer('Buyurtma topilmadi', true);
        return;
    }
    $db->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$status, $o['id']]);
    $label = STATUSES[$status];
    $bot->send($o['user_id'], "📦 Buyurtma #{$o['id']} holati: <b>$label</b>");
    $c->answer("Holat: $label");
    $base = preg_replace('~\n\n<b>Holat: .*</b>$~s', '', $c->htmlText());
    $c->edit("$base\n\n<b>Holat: $label</b>", status_kb((int)$o['id']));
});

$bot->command('admin', function (Ctx $c) use ($bot, $db) {
    if (!$bot->isAdmin($c->uid)) {
        return;
    }
    $q = $db->prepare('SELECT COUNT(*), COALESCE(SUM(total), 0) FROM orders WHERE created_at LIKE ?');
    $q->execute([date('Y-m-d') . '%']);
    [$todayN, $todaySum] = $q->fetch(PDO::FETCH_NUM);
    [$allN, $allSum] = $db->query("SELECT COUNT(*), COALESCE(SUM(total), 0) FROM orders WHERE status != 'canceled'")->fetch(PDO::FETCH_NUM);
    $new = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'new'")->fetchColumn();
    $c->reply("📊 <b>Statistika</b>\n\nBugun: $todayN ta buyurtma, " . money($todaySum)
        . "\nJami: $allN ta buyurtma, " . money($allSum) . "\nKo'rib chiqilmagan: $new ta\n\nYangi mahsulot qo'shish: /add");
});

$bot->command('add', function (Ctx $c) use ($bot, $db) {
    if (!$bot->isAdmin($c->uid)) {
        return;
    }
    $buttons = array_map(fn($r) => [$r['name'], "addcat:{$r['id']}"], $db->query('SELECT * FROM categories')->fetchAll());
    $c->update([]);
    $c->setState('add.category');
    $c->reply("Qaysi bo'limga qo'shamiz?", ikb($buttons, 1));
});

$bot->callback('addcat', function (Ctx $c, string $id) use ($bot) {
    if (!$bot->isAdmin($c->uid) || $c->state() !== 'add.category') {
        $c->answer();
        return;
    }
    $c->update(['category_id' => (int)$id]);
    $c->setState('add.name');
    $c->reply('Mahsulot nomi:');
    $c->answer();
});

$bot->state('add.name', function (Ctx $c) {
    if (!$c->text) {
        return;
    }
    $c->update(['name' => trim($c->text)]);
    $c->setState('add.price');
    $c->reply("Narxi (so'mda, faqat raqam):");
});

$bot->state('add.price', function (Ctx $c) {
    $digits = str_replace(' ', '', $c->text ?? '');
    if (!ctype_digit($digits)) {
        $c->reply('Faqat raqam kiriting, masalan: 150000');
        return;
    }
    $c->update(['price' => (int)$digits]);
    $c->setState('add.description');
    $c->reply('Qisqa tavsif:');
});

$bot->state('add.description', function (Ctx $c) {
    if (!$c->text) {
        return;
    }
    $c->update(['description' => trim($c->text)]);
    $c->setState('add.photo');
    $c->reply('Mahsulot rasmini yuboring (yoki /skip):');
});

function save_product(Ctx $c, ?string $photo): void
{
    global $db;
    $d = $c->data();
    $db->prepare('INSERT INTO products (category_id, name, description, price, photo) VALUES (?, ?, ?, ?, ?)')
        ->execute([$d['category_id'], $d['name'], $d['description'], $d['price'], $photo]);
    $c->clear();
    $c->reply('✅ «' . h($d['name']) . "» qo'shildi!");
}

$bot->state('add.photo', function (Ctx $c) {
    if (isset($c->msg['photo'])) {
        save_product($c, end($c->msg['photo'])['file_id']);
    } else {
        $c->reply('Rasm yuboring yoki /skip bosing.');
    }
});

$bot->command('skip', function (Ctx $c) {
    if ($c->state() === 'add.photo') {
        save_product($c, null);
    }
});

$bot->run();
