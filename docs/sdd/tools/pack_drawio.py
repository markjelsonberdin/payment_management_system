"""Rewrite a draw.io file into draw.io's own saved format (compressed <diagram>
content) and print an app.diagrams.net '#R' link that opens it in the browser.
Usage: python3 pack_drawio.py <file.drawio> <link-output.txt>"""
import sys, zlib, base64, urllib.parse, xml.etree.ElementTree as ET

def compress(text):
    # draw.io's Graph.compress: base64( deflateRaw( encodeURIComponent(text) ) )
    data = urllib.parse.quote(text, safe="~()*!.'-_")
    co = zlib.compressobj(9, zlib.DEFLATED, -15)
    return base64.b64encode(co.compress(data.encode()) + co.flush()).decode()

def decompress(b64):
    return urllib.parse.unquote(zlib.decompress(base64.b64decode(b64), -15).decode())

src, link_out = sys.argv[1], sys.argv[2]
root = ET.parse(src).getroot()
model_xml = ET.tostring(root.find('diagram/mxGraphModel'), encoding='unicode')
packed = compress(model_xml)
full = ET.tostring(root, encoding='unicode')
assert decompress(packed) == model_xml                       # round-trip check
# Keep the file's own mxfile and diagram attributes (id, name, agent), only pack the content.
diagram = root.find('diagram')
diagram.remove(diagram.find('mxGraphModel'))
diagram.text = packed
ET.ElementTree(root).write(src, encoding='utf-8', xml_declaration=False)
link = 'https://app.diagrams.net/#R' + urllib.parse.quote(compress(full), safe='')
open(link_out, 'w').write(link + '\n')
print('file bytes:', len(open(src).read()), ' link chars:', len(link))
