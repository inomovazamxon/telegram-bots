# Copyright (c) 2026 Azamxon Inomov — https://github.com/inomovazamxon
# Barcha huquqlar himoyalangan. Faqat ko'rish uchun: nusxalash, ishlatish, o'zgartirish va tarqatish
# muallifning yozma ruxsatisiz taqiqlanadi. Batafsil: LICENSE fayli. / All rights reserved, see LICENSE.
"""
Quiz Bot — test markazi uchun.

Imkoniyatlar:
  • Fanni tanlab test yechish, savollar va variantlar aralashtiriladi
  • Har bir savolga vaqt chegarasi (standart 30 soniya) — vaqt tugasa keyingi savol
  • Natijalar saqlanadi, 🏆 reyting jadvali
  • Yuqori natijaga PDF sertifikat
  • Admin: /stats — umumiy statistika
"""
import asyncio
import logging
import os
import random
import sqlite3
from dataclasses import dataclass, field
from datetime import datetime
from pathlib import Path

from aiogram import Bot, Dispatcher, F, Router
from aiogram.client.default import DefaultBotProperties
from aiogram.enums import ParseMode
from aiogram.filters import Command, CommandStart
from aiogram.filters.callback_data import CallbackData
from aiogram.types import BufferedInputFile, CallbackQuery, Message
from aiogram.utils.keyboard import InlineKeyboardBuilder, ReplyKeyboardBuilder
from dotenv import load_dotenv
from fpdf import FPDF

from questions import SUBJECTS

BASE = Path(__file__).parent
load_dotenv(BASE / ".env")

BOT_TOKEN = os.getenv("BOT_TOKEN", "")
ADMIN_IDS = {int(x) for x in os.getenv("ADMIN_IDS", "").replace(" ", "").split(",") if x}
CENTER_NAME = os.getenv("CENTER_NAME", "Bilim Test Markazi")
QUESTION_SECONDS = int(os.getenv("QUESTION_SECONDS", "30"))
QUESTIONS_PER_TEST = int(os.getenv("QUESTIONS_PER_TEST", "5"))
CERT_PERCENT = int(os.getenv("CERT_PERCENT", "70"))

SUBJECT_KEYS = list(SUBJECTS)  # callback'da indeks bilan uzatamiz

db = sqlite3.connect(BASE / "quiz.db")
db.row_factory = sqlite3.Row
db.execute("""CREATE TABLE IF NOT EXISTS results (
    id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, subject TEXT,
    score INTEGER, total INTEGER, created_at TEXT)""")
db.commit()


@dataclass
class Session:
    subject: str
    questions: list          # [(savol, variantlar, to'g'ri_indeks)] — aralashtirilgan
    idx: int = 0
    score: int = 0
    chat_id: int = 0
    message_id: int = 0
    timer: asyncio.Task | None = field(default=None, repr=False)


sessions: dict[int, Session] = {}


class SubjCb(CallbackData, prefix="subj"):
    i: int


class AnsCb(CallbackData, prefix="ans"):
    q: int      # savol tartib raqami (eski tugmalarni bosishdan himoya)
    o: int      # tanlangan variant


def main_menu():
    kb = ReplyKeyboardBuilder()
    for t in ["📝 Testni boshlash", "🏆 Reyting", "📊 Natijalarim"]:
        kb.button(text=t)
    kb.adjust(1, 2)
    return kb.as_markup(resize_keyboard=True)


router = Router()


@router.message(CommandStart())
async def start(message: Message):
    await message.answer(
        f"Assalomu alaykum! 🎓 <b>{CENTER_NAME}</b> test botiga xush kelibsiz.\n\n"
        f"Har bir testda {QUESTIONS_PER_TEST} ta savol, har biriga {QUESTION_SECONDS} soniya.\n"
        f"{CERT_PERCENT}% va undan yuqori natijaga — 📄 sertifikat!",
        reply_markup=main_menu(),
    )


@router.message(F.text == "📝 Testni boshlash")
async def choose_subject(message: Message):
    kb = InlineKeyboardBuilder()
    for i, name in enumerate(SUBJECT_KEYS):
        kb.button(text=name, callback_data=SubjCb(i=i))
    kb.adjust(1)
    await message.answer("Fanni tanlang:", reply_markup=kb.as_markup())


@router.callback_query(SubjCb.filter())
async def begin(call: CallbackQuery, callback_data: SubjCb, bot: Bot):
    uid = call.from_user.id
    old = sessions.pop(uid, None)
    if old and old.timer:
        old.timer.cancel()

    subject = SUBJECT_KEYS[callback_data.i]
    picked = random.sample(SUBJECTS[subject], min(QUESTIONS_PER_TEST, len(SUBJECTS[subject])))
    shuffled = []
    for text, options, correct in picked:
        order = list(range(len(options)))
        random.shuffle(order)
        shuffled.append((text, [options[i] for i in order], order.index(correct)))

    sessions[uid] = Session(subject=subject, questions=shuffled, chat_id=call.message.chat.id)
    await call.message.edit_text(f"{subject} — test boshlandi! 🚀")
    await call.answer()
    await send_question(bot, uid)


async def send_question(bot: Bot, uid: int):
    s = sessions[uid]
    text, options, _ = s.questions[s.idx]
    kb = InlineKeyboardBuilder()
    for i, opt in enumerate(options):
        kb.button(text=opt, callback_data=AnsCb(q=s.idx, o=i))
    kb.adjust(2)
    msg = await bot.send_message(
        s.chat_id,
        f"<b>Savol {s.idx + 1}/{len(s.questions)}</b>  ⏱ {QUESTION_SECONDS} soniya\n\n{text}",
        reply_markup=kb.as_markup(),
    )
    s.message_id = msg.message_id
    s.timer = asyncio.create_task(question_timeout(bot, uid, s.idx))


async def question_timeout(bot: Bot, uid: int, q_idx: int):
    await asyncio.sleep(QUESTION_SECONDS)
    s = sessions.get(uid)
    if not s or s.idx != q_idx:
        return
    _, options, correct = s.questions[q_idx]
    await bot.edit_message_text(
        chat_id=s.chat_id, message_id=s.message_id,
        text=f"⏰ Vaqt tugadi! To'g'ri javob: <b>{options[correct]}</b>",
    )
    await next_step(bot, uid)


@router.callback_query(AnsCb.filter())
async def answer(call: CallbackQuery, callback_data: AnsCb, bot: Bot):
    uid = call.from_user.id
    s = sessions.get(uid)
    if not s or callback_data.q != s.idx:
        return await call.answer("Bu savol yopilgan", show_alert=False)
    if s.timer:
        s.timer.cancel()
    text, options, correct = s.questions[s.idx]
    if callback_data.o == correct:
        s.score += 1
        result = f"✅ To'g'ri! <b>{options[correct]}</b>"
    else:
        result = f"❌ Noto'g'ri. Siz: {options[callback_data.o]}\nTo'g'ri javob: <b>{options[correct]}</b>"
    await call.message.edit_text(f"<b>Savol {s.idx + 1}:</b> {text}\n\n{result}")
    await call.answer()
    await next_step(bot, uid)


async def next_step(bot: Bot, uid: int):
    s = sessions[uid]
    s.idx += 1
    if s.idx < len(s.questions):
        await send_question(bot, uid)
    else:
        await finish(bot, uid)


async def finish(bot: Bot, uid: int):
    s = sessions.pop(uid)
    user = await bot.get_chat(uid)
    name = user.full_name
    total = len(s.questions)
    percent = round(s.score * 100 / total)
    db.execute("INSERT INTO results (user_id, name, subject, score, total, created_at) VALUES (?, ?, ?, ?, ?, ?)",
               (uid, name, s.subject, s.score, total, datetime.now().isoformat(timespec="minutes")))
    db.commit()

    place = db.execute(
        """SELECT COUNT(*) + 1 FROM (SELECT user_id, SUM(score) AS pts FROM results GROUP BY user_id)
           WHERE pts > (SELECT SUM(score) FROM results WHERE user_id = ?)""", (uid,)
    ).fetchone()[0]
    emoji = "🎉" if percent >= CERT_PERCENT else "💪"
    await bot.send_message(
        s.chat_id,
        f"{emoji} <b>Test yakunlandi!</b>\n\n{s.subject}\nNatija: <b>{s.score}/{total}</b> ({percent}%)\n"
        f"🏆 Umumiy reytingda: {place}-o'rin",
        reply_markup=main_menu(),
    )
    if percent >= CERT_PERCENT:
        pdf = make_certificate(name, s.subject, s.score, total, percent)
        await bot.send_document(s.chat_id, BufferedInputFile(pdf, filename="sertifikat.pdf"),
                                caption="📄 Sertifikatingiz! Tabriklaymiz!")
    else:
        await bot.send_message(s.chat_id, f"Sertifikat olish uchun kamida {CERT_PERCENT}% kerak. Yana urinib ko'ring!")


# ───────────────────────── PDF sertifikat ─────────────────────────
CYR = dict(zip("абвгдеёжзийклмнопрстуфхцчшщъыьэюяўқғҳ",
               ["a", "b", "v", "g", "d", "e", "yo", "j", "z", "i", "y", "k", "l", "m", "n", "o", "p", "r", "s",
                "t", "u", "f", "x", "ts", "ch", "sh", "sh", "", "i", "", "e", "yu", "ya", "o'", "q", "g'", "h"]))


def latin(text: str) -> str:
    """Standart PDF shriftlari faqat lotin harflarini qo'llaydi."""
    out = []
    for ch in text:
        low = ch.lower()
        if low in CYR:
            t = CYR[low]
            out.append(t.capitalize() if ch.isupper() else t)
        else:
            out.append(ch)
    s = "".join(out).replace("ʻ", "'").replace("ʼ", "'").replace("‘", "'").replace("’", "'")
    return s.encode("latin-1", "ignore").decode("latin-1").strip() or "Ishtirokchi"


def make_certificate(name: str, subject: str, score: int, total: int, percent: int) -> bytes:
    subject_clean = latin(subject).strip()
    pdf = FPDF(orientation="L", format="A4")
    pdf.add_page()
    pdf.set_auto_page_break(False)
    # Ramka
    pdf.set_draw_color(42, 171, 238)
    pdf.set_line_width(3)
    pdf.rect(10, 10, 277, 190)
    pdf.set_line_width(0.8)
    pdf.rect(16, 16, 265, 178)

    pdf.set_y(38)
    pdf.set_font("Helvetica", "B", 40)
    pdf.set_text_color(30, 41, 59)
    pdf.cell(0, 18, "SERTIFIKAT", align="C", new_x="LMARGIN", new_y="NEXT")
    pdf.set_font("Helvetica", "", 14)
    pdf.set_text_color(100, 116, 139)
    pdf.cell(0, 10, latin(CENTER_NAME), align="C", new_x="LMARGIN", new_y="NEXT")

    pdf.ln(14)
    pdf.set_font("Helvetica", "", 16)
    pdf.cell(0, 10, "Ushbu sertifikat", align="C", new_x="LMARGIN", new_y="NEXT")
    pdf.set_font("Helvetica", "B", 30)
    pdf.set_text_color(42, 171, 238)
    pdf.cell(0, 18, latin(name), align="C", new_x="LMARGIN", new_y="NEXT")
    pdf.set_font("Helvetica", "", 16)
    pdf.set_text_color(30, 41, 59)
    pdf.multi_cell(0, 9, f"ga \"{subject_clean}\" fanidan testni {score}/{total} ({percent}%)\n"
                         "natija bilan muvaffaqiyatli topshirgani uchun berildi.", align="C")

    pdf.set_y(168)
    pdf.set_font("Helvetica", "", 12)
    pdf.set_text_color(100, 116, 139)
    pdf.cell(0, 8, f"Sana: {datetime.now():%d.%m.%Y}", align="C")
    return bytes(pdf.output())


# ───────────────────────── Reyting va statistika ─────────────────────────
@router.message(F.text == "🏆 Reyting")
async def leaderboard(message: Message):
    rows = db.execute(
        """SELECT name, SUM(score) AS pts, COUNT(*) AS tests FROM results
           GROUP BY user_id ORDER BY pts DESC LIMIT 10"""
    ).fetchall()
    if not rows:
        return await message.answer("Reyting hali bo'sh. Birinchi bo'ling! 🚀")
    medals = ["🥇", "🥈", "🥉"]
    lines = [f"{medals[i] if i < 3 else f'{i + 1}.'} {r['name']} — {r['pts']} ball ({r['tests']} test)"
             for i, r in enumerate(rows)]
    await message.answer("🏆 <b>TOP-10</b>\n\n" + "\n".join(lines))


@router.message(F.text == "📊 Natijalarim")
async def my_results(message: Message):
    rows = db.execute("SELECT * FROM results WHERE user_id = ? ORDER BY id DESC LIMIT 10",
                      (message.from_user.id,)).fetchall()
    if not rows:
        return await message.answer("Siz hali test yechmagansiz.")
    lines = [f"{r['subject']}: {r['score']}/{r['total']} — {r['created_at'][:10]}" for r in rows]
    await message.answer("📊 <b>Oxirgi natijalaringiz</b>\n\n" + "\n".join(lines))


@router.message(Command("stats"), F.from_user.id.in_(ADMIN_IDS))
async def stats(message: Message):
    users = db.execute("SELECT COUNT(DISTINCT user_id) FROM results").fetchone()[0]
    tests = db.execute("SELECT COUNT(*) FROM results").fetchone()[0]
    per = db.execute("SELECT subject, COUNT(*) AS n, ROUND(AVG(score * 100.0 / total)) AS avg "
                     "FROM results GROUP BY subject").fetchall()
    lines = [f"{r['subject']}: {r['n']} ta test, o'rtacha {int(r['avg'])}%" for r in per]
    await message.answer(f"📊 Ishtirokchilar: {users}\nJami testlar: {tests}\n\n" + "\n".join(lines))


async def main():
    logging.basicConfig(level=logging.INFO)
    bot = Bot(BOT_TOKEN, default=DefaultBotProperties(parse_mode=ParseMode.HTML))
    dp = Dispatcher()
    dp.include_router(router)
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
