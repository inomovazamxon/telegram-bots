<?php
// Nusxa olib, nomini config.php qiling va to'ldiring.
// Kompaniya ma'lumotlari — knowledge.txt da (bot faqat shunga tayanib javob beradi).
return [
    'token' => '123456:ABC-sizning-tokeningiz',
    'admin_ids' => [123456789],
    // Operatorlar guruhi yoki operatorning shaxsiy ID si
    'operator_chat_id' => 123456789,
    // Claude API kaliti (https://console.anthropic.com). Kompyuterda `ant auth login`
    // qilgan bo'lsangiz, bo'sh qoldirish mumkin; hostingda kalit kerak.
    'anthropic_api_key' => '',
];
