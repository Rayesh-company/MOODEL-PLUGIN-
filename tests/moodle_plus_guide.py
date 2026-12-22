"""Offline tour checks. Run with Python Playwright and its Chromium browser installed."""

from playwright.sync_api import sync_playwright
from pathlib import Path

root = Path(__file__).resolve().parents[1] / "study"


def handle(route):
    name = route.request.url.split("?")[0].split("/")[-1]
    if name in ["guide.js", "guide-content.js", "guide.css"]:
        route.fulfill(
            path=root / name,
            content_type="text/css" if name.endswith(".css") else "text/javascript",
        )
    elif name == "guide.php":
        route.fulfill(json={"account": "demo"})
    else:
        route.fulfill(
            content_type="text/html",
            body='<html lang="fa"><body><script type=module src="/study/guide.js?v=1"></script><main id="region-main"></main></body></html>',
        )


with sync_playwright() as pw:
    b = pw.chromium.launch()
    p = b.new_page(viewport={"width": 1050, "height": 750})
    p.route("**/*", handle)
    errors = []
    p.on("pageerror", lambda e: errors.append(str(e)))
    p.goto("https://test.local/")
    p.wait_for_function("customElements.get('mp-guide') !== undefined")
    for mode, lang in [
        ("teacher", "fa"),
        ("teacher", "en"),
        ("admin", "ar"),
        ("student", "fa"),
        ("flashcards", "fa"),
        ("reports", "fa"),
        ("site", "en"),
        ("chat", "ar"),
        ("teachchat", "fa"),
        ("quiz", "fa"),
        ("map", "fa"),
        ("reading", "fa"),
        ("feedback", "fa"),
        ("preview", "fa"),
        ("learners", "fa"),
        ("media", "fa"),
    ]:
        if lang == "en" and mode == "teacher":
            p.evaluate("localStorage.removeItem('mp:guide:1:demo:teacher')")
        if mode == "student":
            p.set_viewport_size({"width": 365, "height": 700})
        p.evaluate(
            """([mode,lang])=>{document.querySelector('main').innerHTML='<mp-guide mode="'+mode+'" lang="'+lang+'" course="3"></mp-guide>'}""",
            [mode, lang],
        )
        p.locator("dialog").wait_for(state="visible", timeout=4000)
        picker = p.locator("select")
        if mode in ("teacher", "admin", "student"):
            assert picker.locator("option").count() == {"teacher": 14, "admin": 7, "student": 6}[mode]
        assert p.locator("dialog").evaluate("el => el.scrollWidth <= el.clientWidth")
        for i in range(picker.locator("option").count()):
            if i:
                picker.select_option(str(i))
            assert p.locator("h2").inner_text() and p.locator(".example").inner_text()
            if p.locator(".flip").count():
                p.locator(".flip").click()
                assert p.locator(".flip").get_attribute("aria-expanded") == "true"
        p.locator(".next").click()
        assert not p.locator("dialog").is_visible()
        p.locator(".launch").click()
        assert picker.evaluate("el=>el.selectedIndex") == 0
        p.keyboard.press("Escape")
        p.wait_for_function(
            "(key)=>localStorage.getItem(key)==='seen'", arg="mp:guide:1:demo:" + mode
        )
    p.goto("https://test.local/native")
    p.evaluate(
        """() => { document.querySelector('main').innerHTML='<mp-guide mode="student" account="demo"></mp-guide>' }"""
    )
    p.locator(".launch").wait_for()
    assert p.locator("dialog[open]").count() == 0
    print("16 tours and replay preferences passed")
    assert not errors, errors
    b.close()
