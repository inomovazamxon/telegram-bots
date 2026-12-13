<?php
/*
 * Quiz Bot — test markazi uchun.
 *
 *  • Fanni tanlab test yechish, savollar va variantlar aralashtiriladi
 *  • Har bir savolga vaqt chegarasi (standart 30 soniya). Vaqt tugasa javob qabul qilinmaydi,
 *    keyingi savol o'zi chiqadi (cron yoki botga kelgan navbatdagi xabar bilan)
 *  • Natijalar saqlanadi, 🏆 reyting jadvali
 *  • Yuqori natijaga PDF sertifikat
 *  • Admin: /stats — umumiy statistika
 */
require_once __DIR__ . '/../lib/telegram.php';
require_once __DIR__ . '/../lib/pdf.php';

$bot = new Bot(__DIR__, ['center_name' => 'Bilim Test Markazi', 'question_seconds' => 30,
                         'questions_per_test' => 5, 'cert_percent' => 70]);
$db = $bot->db;
$SUBJECTS = require __DIR__ . '/questions.php';

$db->exec("
CREATE TABLE IF NOT EXISTS results (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, subject TEXT,
    score INTEGER, total INTEGER, created_at TEXT);
CREATE TABLE IF NOT EXISTS sessions (user_id INTEGER PRIMARY KEY, name TEXT, subject TEXT, questions TEXT,
    idx INTEGER, score INTEGER, chat_id INTEGER, message_id INTEGER, deadline INTEGER);
");

function main_menu(): array
{
    return rkb(['📝 Testni boshlash', '🏆 Reyting', '📊 Natijalarim'], 1, 2);
}

function load_session(int $uid): ?array
{
    global $db;
    $q = $db->prepare('SELECT * FROM sessions WHERE user_id = ?');
    $q->execute([$uid]);
    $s = $q->fetch();
    if ($s) {
        $s['questions'] = json_decode($s['questions'], true);
    }
    return $s ?: null;
}

function save_session(array $s): void
{
    global $db;
    $db->prepare('INSERT OR REPLACE INTO sessions VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $s['user_id'], $s['name'], $s['subject'], json_encode($s['questions'], JSON_UNESCAPED_UNICODE),
        $s['idx'], $s['score'], $s['chat_id'], $s['message_id'], $s['deadline'],
    ]);
}

$bot->command('start', function (Ctx $c) use ($bot) {
    $c->reply('Assalomu alaykum! 🎓 <b>' . h($bot->cfg('center_name')) . "</b> test botiga xush kelibsiz.\n\n"
        . "Har bir testda {$bot->cfg('questions_per_test')} ta savol, har biriga {$bot->cfg('question_seconds')} soniya.\n"
        . "{$bot->cfg('cert_percent')}% va undan yuqori natijaga — 📄 sertifikat!", main_menu());
});

$bot->text('📝 Testni boshlash', function (Ctx $c) use ($SUBJECTS) {
    $buttons = [];
    foreach (array_keys($SUBJECTS) as $i => $name) {
        $buttons[] = [$name, "subj:$i"];
    }
    $c->reply('Fanni tanlang:', ikb($buttons, 1));
});

$bot->callback('subj', function (Ctx $c, string $i) use ($SUBJECTS, $bot) {
    $keys = array_keys($SUBJECTS);
    $subject = $keys[(int)$i] ?? null;
    if ($subject === null) {
        $c->answer();
        return;
    }
    $pool = $SUBJECTS[$subject];
    shuffle($pool);
    $questions = [];
    foreach (array_slice($pool, 0, (int)$bot->cfg('questions_per_test')) as [$text, $options, $correct]) {
        $order = array_keys($options);
        shuffle($order);
        $questions[] = [$text, array_map(fn($k) => $options[$k], $order), array_search($correct, $order, true)];
    }
    save_session(['user_id' => $c->uid, 'name' => $c->name() ?: 'Ishtirokchi', 'subject' => $subject,
        'questions' => $questions, 'idx' => 0, 'score' => 0, 'chat_id' => $c->chatId, 'message_id' => 0, 'deadline' => 0]);
    $c->edit(h($subject) . ' — test boshlandi! 🚀');
    $c->answer();
    send_question($c->uid);
});

function send_question(int $uid): void
{
    global $bot;
    $s = load_session($uid);
    [$text, $options] = $s['questions'][$s['idx']];
    $buttons = [];
    foreach ($options as $i => $opt) {
        $buttons[] = [$opt, "ans:{$s['idx']}:$i"];
    }
    $sec = (int)$bot->cfg('question_seconds');
    $msg = $bot->send($s['chat_id'], '<b>Savol ' . ($s['idx'] + 1) . '/' . count($s['questions']) . "</b>  ⏱ $sec soniya\n\n" . h($text), ikb($buttons, 2));
    $s['message_id'] = $msg['message_id'] ?? 0;
    $s['deadline'] = time() + $sec;
    save_session($s);
}

/** Vaqti tugagan savollarni yopadi va keyingisiga o'tadi */
function expire_questions(): void
{
    global $db, $bot;
    $q = $db->prepare('SELECT user_id FROM sessions WHERE deadline > 0 AND deadline < ?');
    $q->execute([time()]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        $s = load_session((int)$uid);
        // Boshqa jarayon allaqachon yopgan bo'lsa, qayta yopmaymiz
        $lock = $db->prepare('UPDATE sessions SET deadline = 0 WHERE user_id = ? AND deadline = ?');
        $lock->execute([$s['user_id'], $s['deadline']]);
        if ($lock->rowCount() === 0) {
            continue;
        }
        [, $options, $correct] = $s['questions'][$s['idx']];
        $bot->call('editMessageText', ['chat_id' => $s['chat_id'], 'message_id' => $s['message_id'],
            'text' => "⏰ Vaqt tugadi! To'g'ri javob: <b>" . h($options[$correct]) . '</b>', 'parse_mode' => 'HTML']);
        next_step((int)$uid);
    }
}

$bot->before(fn() => expire_questions());
$bot->cron(fn() => expire_questions());

$bot->callback('ans', function (Ctx $c, string $qIdx, string $opt) {
    $s = load_session($c->uid);
    if (!$s || (int)$qIdx !== (int)$s['idx'] || $s['deadline'] === 0) {
        $c->answer('Bu savol yopilgan');
        return;
    }
    if (time() > $s['deadline']) {
        $c->answer('⏰ Vaqt tugadi', true);
        expire_questions();
        return;
    }
    global $db;
    // Ikki marta bosilishdan himoya
    $lock = $db->prepare('UPDATE sessions SET deadline = 0 WHERE user_id = ? AND deadline = ?');
    $lock->execute([$c->uid, $s['deadline']]);
    if ($lock->rowCount() === 0) {
        $c->answer('Bu savol yopilgan');
        return;
    }
    [$text, $options, $correct] = $s['questions'][$s['idx']];
    $o = (int)$opt;
    if ($o === $correct) {
        $db->prepare('UPDATE sessions SET score = score + 1 WHERE user_id = ?')->execute([$c->uid]);
        $result = "✅ To'g'ri! <b>" . h($options[$correct]) . '</b>';
    } else {
        $result = "❌ Noto'g'ri. Siz: " . h($options[$o] ?? '?') . "\nTo'g'ri javob: <b>" . h($options[$correct]) . '</b>';
    }
    $c->edit('<b>Savol ' . ($s['idx'] + 1) . ':</b> ' . h($text) . "\n\n$result");
    $c->answer();
    next_step($c->uid);
});

function next_step(int $uid): void
{
    global $db;
    $db->prepare('UPDATE sessions SET idx = idx + 1 WHERE user_id = ?')->execute([$uid]);
    $s = load_session($uid);
    if ($s['idx'] < count($s['questions'])) {
        send_question($uid);
    } else {
        finish($s);
    }
}

function finish(array $s): void
{
    global $db, $bot;
    $db->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$s['user_id']]);
    $total = count($s['questions']);
    $percent = (int)round($s['score'] * 100 / $total);
    $db->prepare('INSERT INTO results (user_id, name, subject, score, total, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$s['user_id'], $s['name'], $s['subject'], $s['score'], $total, date('Y-m-d\TH:i')]);
    $q = $db->prepare('SELECT COUNT(*) + 1 FROM (SELECT user_id, SUM(score) AS pts FROM results GROUP BY user_id)
                       WHERE pts > (SELECT SUM(score) FROM results WHERE user_id = ?)');
    $q->execute([$s['user_id']]);
    $place = $q->fetchColumn();
    $cert = (int)$bot->cfg('cert_percent');
    $emoji = $percent >= $cert ? '🎉' : '💪';
    $bot->send($s['chat_id'], "$emoji <b>Test yakunlandi!</b>\n\n" . h($s['subject']) . "\nNatija: <b>{$s['score']}/$total</b> ($percent%)\n"
        . "🏆 Umumiy reytingda: $place-o'rin", main_menu());
    if ($percent >= $cert) {
        $pdf = make_certificate($s['name'], $s['subject'], $s['score'], $total, $percent);
        $bot->call('sendDocument', ['chat_id' => $s['chat_id'], 'caption' => '📄 Sertifikatingiz! Tabriklaymiz!',
            'document' => new CURLStringFile($pdf, 'sertifikat.pdf', 'application/pdf')]);
    } else {
        $bot->send($s['chat_id'], "Sertifikat olish uchun kamida $cert% kerak. Yana urinib ko'ring!");
    }
}

/* ───────────── PDF sertifikat ───────────── */
function make_certificate(string $name, string $subject, int $score, int $total, int $percent): string
{
    global $bot;
    $mm = 72 / 25.4;   // millimetrni pt ga
    $pdf = new MiniPdf(true);
    $pdf->rect(10 * $mm, 10 * $mm, 277 * $mm, 190 * $mm, [42, 171, 238], 3 * $mm);
    $pdf->rect(16 * $mm, 16 * $mm, 265 * $mm, 178 * $mm, [42, 171, 238], 0.8 * $mm);
    $dark = [30, 41, 59];
    $gray = [100, 116, 139];
    $pdf->centered('SERTIFIKAT', 38 * $mm, 40, $dark, true);
    $pdf->centered(latin($bot->cfg('center_name')), 58 * $mm, 14, $gray);
    $pdf->centered('Ushbu sertifikat', 84 * $mm, 16, $gray);
    $person = MiniPdf::ascii(latin($name)) ?: 'Ishtirokchi';
    $pdf->centered($person, 96 * $mm, 30, [42, 171, 238], true);
    $pdf->centered('ga "' . MiniPdf::ascii(latin($subject)) . "\" fanidan testni $score/$total ($percent%)", 118 * $mm, 16, $dark);
    $pdf->centered('natija bilan muvaffaqiyatli topshirgani uchun berildi.', 127 * $mm, 16, $dark);
    $pdf->centered('Sana: ' . date('d.m.Y'), 168 * $mm, 12, $gray);
    return $pdf->output();
}

/* ───────────── Reyting va statistika ───────────── */
$bot->text('🏆 Reyting', function (Ctx $c) use ($db) {
    $rows = $db->query('SELECT MAX(name) AS name, SUM(score) AS pts, COUNT(*) AS tests FROM results
                        GROUP BY user_id ORDER BY pts DESC LIMIT 10')->fetchAll();
    if (!$rows) {
        $c->reply("Reyting hali bo'sh. Birinchi bo'ling! 🚀");
        return;
    }
    $medals = ['🥇', '🥈', '🥉'];
    $lines = [];
    foreach ($rows as $i => $r) {
        $lines[] = ($medals[$i] ?? ($i + 1) . '.') . ' ' . h($r['name']) . " — {$r['pts']} ball ({$r['tests']} test)";
    }
    $c->reply("🏆 <b>TOP-10</b>\n\n" . implode("\n", $lines));
});

$bot->text('📊 Natijalarim', function (Ctx $c) use ($db) {
    $q = $db->prepare('SELECT * FROM results WHERE user_id = ? ORDER BY id DESC LIMIT 10');
    $q->execute([$c->uid]);
    $rows = $q->fetchAll();
    if (!$rows) {
        $c->reply('Siz hali test yechmagansiz.');
        return;
    }
    $lines = array_map(fn($r) => h($r['subject']) . ": {$r['score']}/{$r['total']} — " . substr($r['created_at'], 0, 10), $rows);
    $c->reply("📊 <b>Oxirgi natijalaringiz</b>\n\n" . implode("\n", $lines));
});

$bot->command('stats', function (Ctx $c) use ($db, $bot) {
    if (!$bot->isAdmin($c->uid)) {
        return;
    }
    $users = $db->query('SELECT COUNT(DISTINCT user_id) FROM results')->fetchColumn();
    $tests = $db->query('SELECT COUNT(*) FROM results')->fetchColumn();
    $per = $db->query('SELECT subject, COUNT(*) AS n, ROUND(AVG(score * 100.0 / total)) AS avg FROM results GROUP BY subject')->fetchAll();
    $lines = array_map(fn($r) => h($r['subject']) . ": {$r['n']} ta test, o'rtacha " . (int)$r['avg'] . '%', $per);
    $c->reply("📊 Ishtirokchilar: $users\nJami testlar: $tests\n\n" . implode("\n", $lines));
});

$bot->run();
