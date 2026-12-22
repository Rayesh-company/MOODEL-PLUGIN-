"""Play generated audio in Chromium with the old range request rejected."""
import subprocess
import tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright

script = Path(__file__).resolve().parents[1] / 'study' / 'podcast.js'
with tempfile.TemporaryDirectory() as d, sync_playwright() as pw:
    sound = Path(d)/'lesson.mp3'
    subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','sine=frequency=440:duration=2',str(sound)],check=True)
    b = pw.chromium.launch()
    p = b.new_page()
    def serve(route):
        if route.request.url.endswith('.js'):
            return route.fulfill(path=script, content_type='application/javascript')
        if route.request.url.endswith('.mp3') or 'range' in route.request.headers:
            return route.fulfill(status=407,body='login')
        if 'podcast.php' in route.request.url:
            return route.fulfill(path=sound,content_type='audio/mp3')
        route.fulfill(content_type='text/html',body='<html lang="fa"><script type="module" src="/podcast.js" data-mp-audio="/podcast.php?id=17"></script><main id="region-main"><div class="resourcecontent"><audio src="/old.mp3"></audio></div></main></html>')
    p.route('**/*',serve)
    p.goto('https://test.local/')
    p.wait_for_function('document.querySelector("section audio")?.readyState >= 2',timeout=5000)
    p.locator('section audio').evaluate('el=>el.play()')
    p.wait_for_function('document.querySelector("section audio").currentTime > .4',timeout=4000)
    assert p.locator('.resourcecontent').is_hidden()
    print('MP3 playback advanced past 400 ms')
    b.close()
