from pathlib import Path
import mimetypes
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright
root=Path('var')
def serve(r):
 path=urlsplit(r.request.url).path
 file=Path('public'+path) if path.startswith('/assets/') else root/(path[1:]+'.html')
 r.fulfill(status=200,content_type=mimetypes.guess_type(file)[0],body=file.read_bytes())
with sync_playwright() as p:
 b=p.chromium.launch(channel='chrome',args=['--no-sandbox','--disable-dev-shm-usage'])
 page=b.new_page()
 page.route('**/*',serve)
 for w in [1440,390,320,768]:
  page.set_viewport_size({'width':w,'height':940})
  for key in ['home','site','list','profile','log','gate']:
   page.goto('https://test.invalid/'+key)
   page.evaluate('document.fonts.ready')
   if key=='site':
    assert not page.locator('.closing').is_visible()
    page.locator('input[value=closed]').check()
    assert page.locator('.closing').is_visible()
   if key=='profile':page.locator('summary').last.click()
   if key=='home':
    assert page.evaluate("document.fonts.check('15px Inter') && !!document.querySelector('.hero')")
   if (w,key) in [(1440,'home'),(390,'site'),(390,'home'),(1440,'profile')]:
    import base64
    img=base64.b64encode(page.screenshot(type='jpeg',quality=70,full_page=True)).decode()
    for i in range(0,len(img),3000):print(f'PIC-{key}-{w} '+img[i:i+3000])
   assert page.evaluate('document.documentElement.scrollWidth')<=w,(w,key)
  print(w,'checked')
 b.close()
