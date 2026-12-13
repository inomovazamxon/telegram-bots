<?php
// Nusxa olib, nomini config.php qiling va to'ldiring.
return [
    'token' => '123456:ABC-sizning-tokeningiz',
    'admin_ids' => [123456789],
    // Postlar joylanadigan kanal: '@kanal_nomi' yoki -100... (bot kanalda ADMIN bo'lishi shart)
    'channel_id' => '@kanal_nomi',
    // Majburiy obuna kanallari. Bot bu kanallarda ham admin bo'lishi kerak. Bo'sh: []
    'required_channels' => ['@kanal_nomi'],
    // Obunadan so'ng foydalanuvchiga beriladigan bonus matni
    'bonus_text' => '🎁 Rahmat! Mana sizning bonusingiz: https://example.com/bonus.pdf',
];
