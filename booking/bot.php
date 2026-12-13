<?php
/*
 * Booking Bot — sartaroshxona uchun onlayn navbat.
 *
 *  • Xizmat → usta → kun → bo'sh vaqt tanlash (band vaqtlar ko'rinmaydi)
 *  • Telefon raqami bir marta so'raladi
 *  • Navbatdan 1 soat oldin avtomatik eslatma (cron)
 *  • "Mening navbatlarim" va bekor qilish
 *  • Admin: har bir yangi navbat haqida xabar, /today — bugungi jadval
 *  • Ixtiyoriy: har bir navbat Google Sheets jadvaliga yoziladi
 */
require_once __DIR__ . '/../lib/telegram.php';
require_once __DIR__ . '/../lib/sheets.php';

$bot = new Bot(__DIR__, ['salon_name' => 'Barber Style', 'salon_address' => 'Toshkent', 'google_sheet_id' => '']);
$db = $bot->db;

/* ───────────── Salon sozlamalari — o'zingizga moslang ───────────── */
const SERVICES = [                       // nomi, daqiqa, narx
    'haircut' => ['✂️ Soch olish', 60, 80000],
    'beard' => ['🧔 Soqol', 30, 40000],
    'combo' => ['💆 Kompleks', 90, 110000],
];
const MASTERS = ['jasur' => 'Jasur', 'bekzod' => 'Bekzod', 'sardor' => 'Sardor'];
const WORK_HOURS = [10, 20];            // 10:00 dan 20:00 gacha
const SLOT_MINUTES = 30;                 // vaqtlar har 30 daqiqada
const DAYS_AHEAD = 7;
const DAY_OFF = [7];                     // 7 = yakshanba (1 = dushanba)
const WEEKDAYS = [1 => 'Du', 'Se', 'Ch', 'Pa', 'Ju', 'Sh', 'Ya'];

$db->exec("
CREATE TABLE IF NOT EXISTS clients (user_id INTEGER PRIMARY KEY, name TEXT, phone TEXT);
CREATE TABLE IF NOT EXISTS bookings (id INTEGER PRIMARY KEY, user_id INTEGER, service TEXT, master TEXT,
    start TEXT, end TEXT, status TEXT DEFAULT 'active', reminded INTEGER DEFAULT 0);
");

/** Ustaning shu kundagi bo'sh vaqtlari (DateTimeImmutable ro'yxati) */
function free_slots(string $master, string $day, int $duration): array
{
    global $db;
    $q = $db->prepare("SELECT start, end FROM bookings WHERE master = ? AND status = 'active' AND start LIKE ?");
    $q->execute([$master, "$day%"]);
    $busy = array_map(fn($b) => [new DateTimeImmutable($b['start']), new DateTimeImmutable($b['end'])], $q->fetchAll());
    $limit = new DateTimeImmutable('+30 minutes');
    $t = new DateTimeImmutable(sprintf('%s %02d:00', $day, WORK_HOURS[0]));
    $close = new DateTimeImmutable(sprintf('%s %02d:00', $day, WORK_HOURS[1]));
    $slots = [];
    while (($end = $t->modify("+$duration minutes")) <= $close) {
        $overlaps = false;
        foreach ($busy as [$bs, $be]) {
            if ($t < $be && $end > $bs) {
                $overlaps = true;
                break;
            }
        }
        if ($t > $limit && !$overlaps) {
            $slots[] = $t;
        }
        $t = $t->modify('+' . SLOT_MINUTES . ' minutes');
    }
    return $slots;
}

/** Google Sheets'ga yozadi (sozlangan bo'lsa). Xato botni to'xtatmaydi. */
function sync_to_sheet(array $row): void
{
    global $bot;
    $creds = __DIR__ . '/data/google-credentials.json';
    if (!$bot->cfg('google_sheet_id') || !is_file($creds)) {
        return;
    }
    if ($err = sheets_append($creds, $bot->cfg('google_sheet_id'), $row)) {
        $bot->log($err);
    }
}

function main_menu(): array
{
    return rkb(['📅 Navbat olish', '🗒 Mening navbatlarim', '💈 Xizmatlar va narxlar', '📍 Manzil'], 2);
}

$bot->command('start', function (Ctx $c) use ($bot) {
    $c->clear();
    $c->reply('Assalomu alaykum! 💈 <b>' . h($bot->cfg('salon_name')) . "</b> ga xush kelibsiz.\n"
        . 'Navbatga yozilish uchun «📅 Navbat olish» ni bosing.', main_menu());
});

$bot->text('💈 Xizmatlar va narxlar', function (Ctx $c) {
    $lines = array_map(fn($s) => "{$s[0]} — " . money($s[2]) . " ({$s[1]} daqiqa)", SERVICES);
    $c->reply("💈 <b>Xizmatlar</b>\n\n" . implode("\n", $lines));
});

$bot->text('📍 Manzil', function (Ctx $c) use ($bot) {
    $c->reply('📍 ' . h($bot->cfg('salon_address')) . "\n🕙 Ish vaqti: " . WORK_HOURS[0] . ':00 – ' . WORK_HOURS[1] . ':00 (yakshanba dam)');
});

$bot->text('📅 Navbat olish', function (Ctx $c) {
    $c->clear();
    $buttons = [];
    foreach (SERVICES as $key => [$name, , $price]) {
        $buttons[] = ["$name · " . money($price), "srv:$key"];
    }
    $c->reply('Xizmatni tanlang:', ikb($buttons, 1));
});

$bot->callback('srv', function (Ctx $c, string $key) {
    if (!isset(SERVICES[$key])) {
        $c->answer();
        return;
    }
    $c->update(['service' => $key]);
    $buttons = [];
    foreach (MASTERS as $k => $name) {
        $buttons[] = ["👤 $name", "mst:$k"];
    }
    $c->edit('Ustani tanlang:', ikb($buttons, 3));
    $c->answer();
});

$bot->callback('mst', function (Ctx $c, string $key) {
    $service = $c->get('service');
    if (!isset(MASTERS[$key]) || !$service) {
        $c->answer('Iltimos, qaytadan boshlang: «📅 Navbat olish»', true);
        return;
    }
    $c->update(['master' => $key]);
    $buttons = [];
    for ($i = 0; $i < DAYS_AHEAD; $i++) {
        $d = new DateTimeImmutable("today +$i days");
        if (in_array((int)$d->format('N'), DAY_OFF, true) || !free_slots($key, $d->format('Y-m-d'), SERVICES[$service][1])) {
            continue;
        }
        $label = $i === 0 ? 'Bugun' : ($i === 1 ? 'Ertaga' : WEEKDAYS[(int)$d->format('N')] . ' ' . $d->format('d.m'));
        $buttons[] = [$label, 'day:' . $d->format('Y-m-d')];
    }
    if (!$buttons) {
        $c->edit("😔 Yaqin kunlarda bu ustada bo'sh vaqt yo'q. Boshqa ustani tanlang.");
    } else {
        $c->edit('Usta: <b>' . MASTERS[$key] . "</b>\nKunni tanlang:", ikb($buttons, 3));
    }
    $c->answer();
});

$bot->callback('day', function (Ctx $c, string $date) {
    $d = $c->data();
    if (empty($d['master']) || empty($d['service']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $c->answer('Iltimos, qaytadan boshlang: «📅 Navbat olish»', true);
        return;
    }
    $c->update(['date' => $date]);
    $slots = free_slots($d['master'], $date, SERVICES[$d['service']][1]);
    if (!$slots) {
        $c->answer("Bu kunda bo'sh vaqt qolmadi", true);
        return;
    }
    $buttons = array_map(fn($s) => [$s->format('H:i'), 'tm:' . $s->format('Hi')], $slots);
    $c->edit('📅 ' . date('d.m.Y', strtotime($date)) . " — bo'sh vaqtlar:", ikb($buttons, 4));
    $c->answer();
});

$bot->callback('tm', function (Ctx $c, string $hhmm) use ($db) {
    if (!$c->get('date') || !preg_match('/^\d{4}$/', $hhmm)) {
        $c->answer('Iltimos, qaytadan boshlang: «📅 Navbat olish»', true);
        return;
    }
    $c->update(['time' => $hhmm]);
    $c->answer();
    $q = $db->prepare('SELECT 1 FROM clients WHERE user_id = ?');
    $q->execute([$c->uid]);
    if ($q->fetch()) {
        confirm_booking($c);
    } else {
        $c->setState('book.phone');
        $c->reply("Siz bilan bog'lanish uchun telefon raqamingizni yuboring:",
            rkb_once(['text' => '📱 Raqamni yuborish', 'request_contact' => true]));
    }
});

$bot->state('book.phone', function (Ctx $c) use ($db) {
    $phone = $c->msg['contact']['phone_number'] ?? trim($c->text ?? '');
    if ($phone === '') {
        $c->reply('Telefon raqamingizni yuboring:');
        return;
    }
    $db->prepare('INSERT OR REPLACE INTO clients VALUES (?, ?, ?)')->execute([$c->uid, $c->name(), $phone]);
    confirm_booking($c);
});

function confirm_booking(Ctx $c): void
{
    global $db, $bot;
    $d = $c->data();
    $c->clear();
    [$name, $duration, $price] = SERVICES[$d['service']];
    $start = new DateTimeImmutable($d['date'] . ' ' . substr($d['time'], 0, 2) . ':' . substr($d['time'], 2));
    $end = $start->modify("+$duration minutes");

    // Bir vaqtda ikki kishi tanlagan bo'lsa — qayta tekshiramiz
    $free = array_map(fn($s) => $s->format('H:i'), free_slots($d['master'], $d['date'], $duration));
    if (!in_array($start->format('H:i'), $free, true)) {
        $c->reply("😔 Afsuski, bu vaqt hozirgina band bo'ldi. Boshqa vaqt tanlang.", main_menu());
        return;
    }
    $db->prepare('INSERT INTO bookings (user_id, service, master, start, end) VALUES (?, ?, ?, ?, ?)')
        ->execute([$c->uid, $d['service'], $d['master'], $start->format('Y-m-d\TH:i:s'), $end->format('Y-m-d\TH:i:s')]);
    $id = $db->lastInsertId();
    $q = $db->prepare('SELECT * FROM clients WHERE user_id = ?');
    $q->execute([$c->uid]);
    $client = $q->fetch();
    $master = MASTERS[$d['master']];

    $c->reply("✅ <b>Navbatingiz tasdiqlandi!</b>\n\n$name\n👤 Usta: $master\n📅 " . $start->format('d.m.Y')
        . ', ⏰ ' . $start->format('H:i') . "\n💰 " . money($price) . "\n\n1 soat oldin eslatma yuboraman ⏰", main_menu());
    $bot->notifyAdmins("🆕 Navbat #$id: " . $start->format('d.m H:i') . " — $master\n$name\n👤 "
        . h($client['name']) . ' 📱 ' . h($client['phone']));
    sync_to_sheet([$id, $start->format('Y-m-d H:i'), $master, $name, $client['name'], $client['phone'], 'faol']);
}

$bot->text('🗒 Mening navbatlarim', function (Ctx $c) use ($db) {
    $q = $db->prepare("SELECT * FROM bookings WHERE user_id = ? AND status = 'active' AND start > ? ORDER BY start");
    $q->execute([$c->uid, date('Y-m-d\TH:i:s')]);
    $rows = $q->fetchAll();
    if (!$rows) {
        $c->reply("Sizda faol navbat yo'q.");
        return;
    }
    foreach ($rows as $b) {
        $c->reply(SERVICES[$b['service']][0] . ' — ' . MASTERS[$b['master']] . "\n📅 " . date('d.m.Y H:i', strtotime($b['start'])),
            ikb([['❌ Bekor qilish', "cnl:{$b['id']}"]]));
    }
});

$bot->callback('cnl', function (Ctx $c, string $id) use ($db, $bot) {
    $q = $db->prepare('SELECT * FROM bookings WHERE id = ? AND user_id = ?');
    $q->execute([(int)$id, $c->uid]);
    $b = $q->fetch();
    if (!$b || $b['status'] !== 'active') {
        $c->answer('Navbat topilmadi', true);
        return;
    }
    $db->prepare("UPDATE bookings SET status = 'canceled' WHERE id = ?")->execute([$b['id']]);
    $c->edit($c->htmlText() . "\n\n❌ Bekor qilindi");
    $c->answer();
    $s = strtotime($b['start']);
    $bot->notifyAdmins("❌ Navbat #{$b['id']} bekor qilindi (" . date('d.m H:i', $s) . ', ' . MASTERS[$b['master']] . ')');
    sync_to_sheet([$b['id'], date('Y-m-d H:i', $s), MASTERS[$b['master']], SERVICES[$b['service']][0], '', '', 'bekor']);
});

$bot->command('today', function (Ctx $c) use ($db, $bot) {
    if (!$bot->isAdmin($c->uid)) {
        return;
    }
    $q = $db->prepare("SELECT b.*, c.name, c.phone FROM bookings b LEFT JOIN clients c ON c.user_id = b.user_id
                       WHERE b.status = 'active' AND b.start LIKE ? ORDER BY b.master, b.start");
    $q->execute([date('Y-m-d') . '%']);
    $rows = $q->fetchAll();
    if (!$rows) {
        $c->reply("Bugun navbatlar yo'q.");
        return;
    }
    $lines = array_map(fn($r) => '⏰ ' . date('H:i', strtotime($r['start'])) . ' · ' . MASTERS[$r['master']] . ' · '
        . SERVICES[$r['service']][0] . ' · ' . h((string)$r['name']) . ' ' . h((string)$r['phone']), $rows);
    $c->reply('📅 <b>Bugungi navbatlar (' . count($rows) . ")</b>\n\n" . implode("\n", $lines));
});

/* ───────────── Eslatmalar (cron har daqiqada) ───────────── */
$bot->cron(function (Bot $bot) use ($db) {
    $q = $db->prepare("SELECT * FROM bookings WHERE status = 'active' AND reminded = 0 AND start <= ? AND start > ?");
    $q->execute([date('Y-m-d\TH:i:s', strtotime('+1 hour')), date('Y-m-d\TH:i:s')]);
    foreach ($q->fetchAll() as $b) {
        // Avval belgilaymiz — cron ikki marta ishga tushsa ham eslatma bir marta boradi
        $db->prepare('UPDATE bookings SET reminded = 1 WHERE id = ?')->execute([$b['id']]);
        $bot->send($b['user_id'], '⏰ Eslatma: bugun soat <b>' . date('H:i', strtotime($b['start'])) . '</b> da '
            . MASTERS[$b['master']] . " sizni kutadi.\n📍 " . h($bot->cfg('salon_address')));
    }
});

$bot->run();
