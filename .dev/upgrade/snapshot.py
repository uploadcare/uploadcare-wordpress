"""Record every <img> in a post's content: src, HTTP status, size, srcset. Usage: snapshot.py out.json slug..."""
import json, re, sys, urllib.request

def post_images(slug):
    html = urllib.request.urlopen("http://localhost:8890/" + slug + "/").read().decode()
    start = html.find('class="entry-content') if 'class="entry-content' in html else html.find('<main')
    body = html[start:]
    end = body.find('</main>')
    body = body[:end] if end > 0 else body
    rows = []
    featured = re.findall(r'<img\b[^>]*wp-post-image[^>]*>', html)[:1]
    for tag in featured + re.findall(r'<img\b[^>]*>', body):
        src = (re.search(r'\ssrc="([^"]+)"', tag) or [None, ''])[1]
        cls = (re.search(r'class="([^"]*)"', tag) or [None, ''])[1]
        code = '-'
        if src.startswith('http'):
            try:
                code = urllib.request.urlopen(urllib.request.Request(src, method='HEAD'), timeout=20).status
            except Exception as e:  # noqa: BLE001
                code = getattr(e, 'code', 'ERR')
        size = (re.search(r'/-/(?:preview|scale_crop|resize)/(\d+x\d+)', src) or re.search(r'-(\d+x\d+)\.\w+$', src) or [None, 'full'])[1]
        rows.append({'class': cls, 'src': src, 'http': code, 'size': size, 'srcset': 'srcset=' in tag})
    return rows

out = {slug: post_images(slug) for slug in sys.argv[2:]}
json.dump(out, open(sys.argv[1], 'w'), indent=1)
