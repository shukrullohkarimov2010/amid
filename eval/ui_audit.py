"""Проверка кнопок и ссылок страниц «Рабочее место» и «Аналитика» в Chrome.

Запуск из корня после `eval/ui_render.php` и `npm run build`:
    python -B -X utf8 eval/ui_audit.py <папка с dashboard.html и analytics*.html>

Страницы открываются со всеми скриптами приложения (Alpine, Chart.js). Ответы сервера для карточек состояния подставлены,
переходы перехватываются: проверяется, куда ведёт каждая кнопка, а не загрузка чужой страницы. Любая ошибка JS на странице
или нарушение ожидания останавливает проверку.
"""
import json
import mimetypes
import sys
from pathlib import Path
from urllib.parse import parse_qs, unquote, urlparse

from playwright.sync_api import sync_playwright

UI = Path(sys.argv[1])
PUBLIC = Path("public").resolve()
SOURCE = {"state": "ready", "data_until": "2026-12-17", "title": "Данные готовы", "detail": ""}
SYNC = {
    "mart": {"type": "ClickHouse", "name": "Витрина 1С"},
    "coverage": {"has_data": True, "sales": {"last_date": "2026-12-17", "lag_days": 0, "rows": 20101815}},
    "refresh": {"enabled": True, "interval_minutes": 30, "last_success_at": "2026-12-17 14:32:00", "stale": False},
}
checks = 0


def ok(condition, message):
    global checks
    checks += 1
    assert condition, message


def open_page(browser, name, width=1440, height=950):
    page = browser.new_page(viewport={"width": width, "height": height})
    page.errors = []
    page.navigations = []
    page.on("pageerror", lambda e: page.errors.append(str(e)))

    def handle(route):
        url = route.request.url
        path = urlparse(url).path
        if "/build/" in url:
            f = PUBLIC / "build" / url.split("/build/", 1)[1].split("?")[0]
            return route.fulfill(path=str(f), content_type=mimetypes.guess_type(str(f))[0] or "application/octet-stream") if f.exists() else route.abort()
        if path == "/chat/source-status":
            return route.fulfill(json=SOURCE)
        if path == "/one-c/sync-status":
            return route.fulfill(json=SYNC)
        if route.request.is_navigation_request():
            page.navigations.append(url)
            return route.fulfill(body="<html><body>NAV</body></html>", content_type="text/html")
        return route.abort()

    page.route("http://localhost/**", handle)
    page.route(lambda u: not u.startswith(("http://localhost", "data:", "about:")), lambda r: r.abort())
    html = (UI / f"{name}.html").read_text(encoding="utf8").replace("<head>", '<head><base href="http://localhost/">', 1)
    page.set_content(html, wait_until="load")
    page.wait_for_timeout(900)

    return page


def last_nav(page):
    page.wait_for_timeout(250)
    ok(page.navigations, "переход не произошёл")

    return page.navigations[-1]


with sync_playwright() as p:
    browser = p.chromium.launch(channel="chrome", headless=True)

    # ---------- Рабочее место ----------
    page = open_page(browser, "dashboard")
    ok("Добрый" in page.locator(".h-title").inner_text() or "Доброе" in page.locator(".h-title").inner_text() or "Доброй" in page.locator(".h-title").inner_text(), "нет приветствия")
    ok(page.locator(".kpi2").count() == 4, "должно быть четыре показателя")
    ok(page.locator(".kpi2 svg.g-spark").count() >= 3, "у показателей нет графиков")

    chips = page.locator("[data-ask-chips] a")
    ok(chips.count() == 3 and chips.first.is_visible(), "подсказки не показаны при готовых данных")
    for i in range(chips.count()):
        page.locator("[data-ask-chips] a").nth(i).click()
        target = urlparse(last_nav(page))
        ok(target.path == "/chat" and parse_qs(target.query)["prompt"][0] != "", f"подсказка {i} ведёт не в чат")
        page.close()
        page = open_page(browser, "dashboard")

    page.fill("#ask-input", "выручка за ноябрь")
    page.locator(".g-ask-send").click()
    target = urlparse(last_nav(page))
    ok(target.path == "/chat" and parse_qs(target.query)["prompt"] == ["выручка за ноябрь"], "отправка вопроса")
    page.close()

    page = open_page(browser, "dashboard")
    ok(page.locator(".dlg-row").count() >= 1, "нет последних диалогов")
    first = page.locator(".dlg-link").first
    asked = first.locator(".dlg-title").inner_text()
    first.click()
    target = urlparse(last_nav(page))
    ok(target.path == "/chat" and parse_qs(target.query)["prompt"] == [asked], "диалог не повторяет вопрос")
    page.close()

    page = open_page(browser, "dashboard")
    page.get_by_role("link", name="Все чаты").click()
    ok(urlparse(last_nav(page)).path == "/chat", "«Все чаты»")
    page.close()

    page = open_page(browser, "dashboard")
    cards = page.locator(".g-data-card")
    ok(cards.count() == 3 and page.locator(".g-data-card.is-loading").count() == 0, "карточки состояния не заполнились")
    ok("Подключено" in page.locator("#state-title").locator("xpath=ancestor::section").inner_text() or "Витрина" in page.locator("[data-card='source']").inner_text(), "источник не назван")
    ok(page.locator("[data-card='freshness'] .dstate-bar").is_visible(), "нет полосы состояния")
    ok(page.locator("[data-data-error]").is_hidden(), "показана ошибка состояния данных")

    # боковая панель
    page.locator(".side-collapse-btn").click()
    ok(page.evaluate("document.documentElement.dataset.sidebar") == "collapsed", "панель не свернулась")
    page.locator(".side-expand-btn").click()
    ok(page.evaluate("document.documentElement.dataset.sidebar") != "collapsed", "панель не развернулась")

    # меню пользователя
    menu_button = page.locator("header.app-header button[aria-haspopup='menu']")
    menu_button.click()
    page.wait_for_timeout(400)
    ok(page.get_by_role("menuitem", name="Профиль").is_visible() and page.get_by_role("menuitem", name="Выйти").is_visible(), "меню пользователя")
    page.keyboard.press("Escape")
    page.wait_for_timeout(400)
    ok(page.get_by_role("menuitem", name="Профиль").is_hidden(), "меню не закрылось по Escape")
    menu_button.click()
    page.wait_for_timeout(300)
    page.get_by_role("menuitem", name="Профиль").click()
    ok(urlparse(last_nav(page)).path == "/profile", "«Профиль»")
    page.close()

    # быстрый переход
    page = open_page(browser, "dashboard")
    page.keyboard.press("Control+k")
    page.keyboard.type("Чат")
    page.keyboard.press("Enter")
    ok(urlparse(last_nav(page)).path == "/chat", "быстрый переход по Ctrl+K")
    page.close()

    # каждый пункт бокового меню
    page = open_page(browser, "dashboard")
    labels = page.locator("nav .side-link, .app-sidebar-foot .side-link").evaluate_all("els => els.map(e => e.getAttribute('href'))")
    ok(len(labels) >= 8, f"мало пунктов меню: {labels}")
    for href in labels:
        path = urlparse(href).path
        page.locator(f".app-sidebar a[href$='{path}']").first.click()
        ok(urlparse(last_nav(page)).path == path, f"пункт меню {path}")
        page.close()
        page = open_page(browser, "dashboard")
    ok(not page.errors, f"ошибки JS на «Рабочем месте»: {page.errors}")
    page.close()

    # ---------- Аналитика ----------
    page = open_page(browser, "analytics")
    ok(page.locator(".h-title").inner_text() == "Аналитика", "заголовок")
    ok(page.locator(".kpi2").count() == 4, "показатели")
    ok(page.locator("[data-page-chart] canvas").evaluate("c => c.width > 0 && c.height > 0"), "график не нарисован")
    ok(page.locator(".donut-total").inner_text().replace("\xa0", "") != "0", "кольцо пустое")
    shares = [int(s.rstrip("%")) for s in page.locator(".donut-share").all_inner_texts()]
    ok(sum(shares) == 100, f"доли источников дают {sum(shares)}%")
    ok(page.locator(".qt tbody tr").count() >= 1, "таблица обращений пуста")
    ok("Test User" in page.locator(".qt").inner_text(), "в таблице нет автора")

    page.locator("details summary").first.click()
    ok(page.locator("details[open] table").count() >= 1 or page.locator("details[open]").count() >= 1, "таблица значений не раскрылась")

    select = page.locator("#analytics-days")
    ok(select.evaluate("e => [...e.options].map(o => o.value)") == ["7", "14", "30"], "варианты периода")
    ok(not page.errors, f"ошибки JS на «Аналитике»: {page.errors}")
    page.close()

    for days in ["14", "30", "7"]:
        page = open_page(browser, "analytics")
        page.locator("#analytics-days").select_option(days)
        target = urlparse(last_nav(page))
        ok(target.path == "/analytics" and parse_qs(target.query)["days"] == [days], f"период {days}")
        page.close()

    for name in ["analytics14", "analytics30"]:
        page = open_page(browser, name)
        ok(page.locator("[data-page-chart] canvas").evaluate("c => c.width > 0"), f"{name}: график")
        ok(page.locator("#analytics-days").input_value() == name.replace("analytics", ""), f"{name}: выбранный период")
        ok(not page.errors, f"{name}: ошибки JS {page.errors}")
        page.close()

    # ---------- Узкий экран ----------
    for name in ["dashboard", "analytics"]:
        page = open_page(browser, name, width=390, height=800)
        ok(page.evaluate("document.documentElement.scrollWidth <= innerWidth"), f"{name}: горизонтальная прокрутка на 390 px")
        page.get_by_role("button", name="Открыть меню").click()
        page.wait_for_timeout(300)
        ok(page.locator("#app-sidebar").get_attribute("data-open") == "true", f"{name}: меню не открылось")
        page.get_by_role("button", name="Закрыть меню").click()
        page.wait_for_timeout(300)
        ok(page.locator("#app-sidebar").get_attribute("data-open") == "false", f"{name}: меню не закрылось")
        ok(not page.errors, f"{name}: ошибки JS на узком экране {page.errors}")
        page.close()

    browser.close()

print("UI AUDIT OK:", checks, "проверок")
