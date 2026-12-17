"""Скриншоты страниц «Рабочее место» и «Аналитика» после `eval/ui_render.php` (ответы сервера подставлены, как в ui_audit.py)."""
import sys

UI_ARG = sys.argv[1]
sys.argv = ["x", UI_ARG]
exec(open("eval/ui_audit.py", encoding="utf8").read().split("with sync_playwright() as p:")[0])
from playwright.sync_api import sync_playwright

with sync_playwright() as p:
    browser = p.chromium.launch(channel="chrome", headless=True)
    for name, width, height in [("dashboard", 1440, 1000), ("analytics", 1440, 1180), ("dashboard", 390, 1500), ("analytics", 390, 1700)]:
        page = open_page(browser, name, width=width, height=height)
        page.wait_for_timeout(600)
        page.screenshot(path=str(UI / f"real-{name}-{width}.png"), full_page=(width < 1000))
        print("saved", f"final-{name}-{width}.png", "errors:", page.errors)
        page.close()
    browser.close()
