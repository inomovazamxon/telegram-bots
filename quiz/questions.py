# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Test savollari. Har bir savol: (savol matni, [variantlar], to'g'ri javob indeksi 0 dan).
Yangi fan qo'shish uchun SUBJECTS ga yangi kalit qo'shing.
"""

SUBJECTS = {
    "📐 Matematika": [
        ("12 × 8 = ?", ["86", "96", "98", "106"], 1),
        ("144 ning kvadrat ildizi?", ["11", "12", "13", "14"], 1),
        ("Uchburchak ichki burchaklari yig'indisi?", ["90°", "180°", "270°", "360°"], 1),
        ("15% dan 200 nechaga teng?", ["15", "20", "30", "35"], 2),
        ("2³ + 3² = ?", ["13", "15", "17", "19"], 2),
        ("0.5 + 1/4 = ?", ["0.65", "0.75", "0.8", "1"], 1),
        ("Tub sonni toping:", ["21", "27", "29", "33"], 2),
        ("x + 7 = 15 bo'lsa, x = ?", ["6", "7", "8", "9"], 2),
    ],
    "🇬🇧 Ingliz tili": [
        ("\"Apple\" so'zining tarjimasi?", ["Nok", "Olma", "Uzum", "Anor"], 1),
        ("She ___ a teacher.", ["am", "is", "are", "be"], 1),
        ("\"Go\" fe'lining o'tgan zamon shakli?", ["goed", "gone", "went", "going"], 2),
        ("They ___ football every Sunday.", ["plays", "play", "playing", "is play"], 1),
        ("\"Kitob\" inglizchada?", ["Pen", "Book", "Desk", "Bag"], 1),
        ("I have ___ umbrella.", ["a", "an", "the", "—"], 1),
        ("Qaysi biri ko'plik shakli?", ["child", "childs", "children", "childes"], 2),
        ("\"Beautiful\" ning antonimi?", ["Pretty", "Ugly", "Nice", "Lovely"], 1),
    ],
    "📜 Tarix": [
        ("Amir Temur tug'ilgan yil?", ["1336", "1370", "1405", "1320"], 0),
        ("O'zbekiston mustaqillik kuni?", ["1-sentabr", "8-dekabr", "21-mart", "9-may"], 0),
        ("«Boburnoma» muallifi?", ["Navoiy", "Bobur", "Ulug'bek", "Beruniy"], 1),
        ("Ulug'bek rasadxonasi qaysi shaharda?", ["Buxoro", "Xiva", "Samarqand", "Toshkent"], 2),
        ("«Al-jabr» asari muallifi?", ["Ibn Sino", "Al-Xorazmiy", "Farg'oniy", "Beruniy"], 1),
        ("O'zbekiston poytaxti?", ["Samarqand", "Buxoro", "Toshkent", "Namangan"], 2),
    ],
}
