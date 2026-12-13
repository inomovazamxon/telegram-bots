<?php
// Nusxa olib, nomini config.php qiling va to'ldiring. Menyu — bot.php boshidagi MENU da.
return [
    'token' => '123456:ABC-sizning-tokeningiz',
    'admin_ids' => [123456789],
    'cafe_name' => 'Lazzat Kafe',
    // Kuryerlar guruhining ID si (botni guruhga qo'shing), masalan: -1001234567890.
    // 0 bo'lsa buyurtmalar birinchi adminga keladi.
    'courier_chat_id' => 0,
    // Kafe koordinatalari (Google Maps'dan olinadi)
    'cafe_lat' => 41.311081,
    'cafe_lon' => 69.240562,
    // Yetkazish narxi: boshlang'ich + har km uchun
    'delivery_base' => 8000,
    'delivery_per_km' => 2000,
    'delivery_max_km' => 15,
    // Kunlik hisobot adminlarga yuboriladigan soat
    'report_hour' => 23,
];
