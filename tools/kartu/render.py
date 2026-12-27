"""Render kartu ucapan hari raya ke web/hari-raya/<tema>.jpg.
Pakai: npm i @fontsource/marcellus @fontsource/mulish (di folder ini), pip install playwright pillow, lalu: python render.py [tema ...]"""
import base64, io, pathlib, sys
from playwright.sync_api import sync_playwright
from PIL import Image
D = pathlib.Path(__file__).resolve().parent
OUT = D.parents[1] / 'web' / 'hari-raya'; OUT.mkdir(exist_ok=True)
b64 = lambda p: base64.b64encode(p.read_bytes()).decode()
F = D / 'node_modules' / '@fontsource'
face = lambda n, w, f: f"@font-face{{font-family:{n};font-weight:{w};src:url(data:font/woff2;base64,{b64(F / f)})}}"
HTML = f"""<style>{face('Mar',400,'marcellus/files/marcellus-latin-400-normal.woff2')}{face('Mul',400,'mulish/files/mulish-latin-400-normal.woff2')}{face('Mul',700,'mulish/files/mulish-latin-700-normal.woff2')}
body{{margin:0}}svg{{display:block}}</style><div id=x></div><script>{(D/'tema.js').read_text()}
const LOGO='data:image/png;base64,{b64(D.parent/'logo_sk.png')}';
function gambar(k,en){{const t=en?{{...TEMA[k],judul:EN[k][0],pesan:EN[k][1]}}:TEMA[k];sd=7;const n=t.judul.length;let y=n>3?136:n>2?150:178;const big=n>2?46:54;
 const terang=t.ink==='#fff'||t.ink==='#FFE7B0';
 const f=`<filter id="bj" x="-10%" y="-30%" width="120%" height="170%"><feDropShadow dx="0" dy="2.5" stdDeviation="1.6" flood-color="${{terang?'#000':'#fff'}}" flood-opacity="${{terang?.6:.95}}"/><feDropShadow dx="0" dy="0" stdDeviation="7" flood-color="${{terang?'#000':'#fff'}}" flood-opacity="${{terang?.42:.9}}"/></filter>`;
 let s='<g filter="url(#bj)">';t.judul.forEach((j,i)=>{{const kecil=(en?i===0:/^(Selamat|Memperingati|Dirgahayu)/.test(j));const z=kecil?34:big;y+=i?z*1.12:0;s+=`<text x="52" y="${{y}}" font-family="Mar" font-size="${{z}}" fill="${{t.ink}}" class="j">${{j}}</text>`}});
 y+=46;t.pesan.forEach((p,i)=>s+=`<text x="54" y="${{y+i*27}}" font-family="Mul" font-size="17.5" fill="${{t.ink2}}">${{p}}</text>`);
 s+=`<text x="112" y="66" font-family="Mul" font-weight="700" font-size="17" fill="${{t.ink}}">PT. Surya Kamangta</text></g>`;
 x.innerHTML=`<svg xmlns="http://www.w3.org/2000/svg" width="800" height="564" viewBox="0 0 800 564"><defs>${{f}}<filter id="satu"><feFlood flood-color="${{t.ink}}"/><feComposite in2="SourceAlpha" operator="in"/></filter><image id="lg" href="${{LOGO}}" width="600" height="600"/></defs>${{t.art()}}${{s}}
 <g filter="url(#bj)"><image href="${{LOGO}}" x="53" y="37" width="46" height="46" ${{k==='imlek'||k==='pancasila'?'filter="url(#satu)"':''}}/></g></svg>`;
 return document.fonts.ready.then(()=>[...document.querySelectorAll('.j')].map(e=>Math.round(e.getBBox().x+e.getBBox().width)))}}
document.fonts.load('20px Mar');document.fonts.load('20px Mul');document.fonts.load('700 20px Mul')</script>"""
with sync_playwright() as p:
    b = p.chromium.launch(); pg = b.new_page(viewport={'width': 800, 'height': 564}, device_scale_factor=2)
    pg.set_content(HTML); pg.wait_for_timeout(300)
    (OUT / 'en').mkdir(exist_ok=True)
    for k in sys.argv[1:] or pg.evaluate('Object.keys(TEMA)'):
        for en in (False, True):
            w = pg.evaluate('([k,en])=>gambar(k,en)', [k, en]); pg.wait_for_timeout(120)
            f = OUT / ('en' if en else '') / f'{k}.jpg'
            Image.open(io.BytesIO(pg.screenshot())).convert('RGB').save(f, quality=88 if not en else 85, subsampling=0); print(f.relative_to(OUT), w, f.stat().st_size // 1024, 'KB')
    b.close()
