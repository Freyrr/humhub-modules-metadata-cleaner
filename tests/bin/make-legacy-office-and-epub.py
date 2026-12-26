#!/usr/bin/env python3
# Writes the fixtures of the legacy Office and EPUB cleaners to
# tests/codeception/_data/fixtures:
# - meta.doc, meta.xls, meta.ppt: Word, Excel and PowerPoint 97 files made
#   by LibreOffice (soffice) from OpenDocument files with document
#   properties, custom properties and dates;
# - broken.doc: meta.doc cut short;
# - meta.epub (EPUB 3 with calibre data, a contributor, the Apple Books
#   purchase file and calibre bookmarks), meta-epub2.epub (EPUB 2, package
#   document at the root), broken.epub.
# Needs LibreOffice. Only used for development, never at runtime.
import os
import shutil
import subprocess
import tempfile
import zipfile

FIXTURES = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'codeception', '_data', 'fixtures')

META = '''<?xml version="1.0" encoding="UTF-8"?>
<office:document-meta xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:meta="urn:oasis:names:tc:opendocument:xmlns:meta:1.0" xmlns:dc="http://purl.org/dc/elements/1.1/" office:version="1.3"><office:meta>
<dc:title>Secret title</dc:title><dc:subject>Secret subject</dc:subject><dc:description>secret comment</dc:description>
<meta:initial-creator>Mario Rossi</meta:initial-creator><dc:creator>Mario Rossi</dc:creator><meta:keyword>secret</meta:keyword>
<meta:creation-date>2026-11-04T10:11:12</meta:creation-date><dc:date>2026-11-05T10:11:12</dc:date>
<meta:user-defined meta:name="Company">ACME Secret</meta:user-defined>
</office:meta></office:document-meta>'''

NS = ('xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
      'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" '
      'xmlns:presentation="urn:oasis:names:tc:opendocument:xmlns:presentation:1.0" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0"')

DOCUMENTS = {
    'odt': ('application/vnd.oasis.opendocument.text', 'doc',
            '<office:text><text:p>Hello world, this is the document text.</text:p></office:text>'),
    'ods': ('application/vnd.oasis.opendocument.spreadsheet', 'xls',
            '<office:spreadsheet><table:table table:name="Budget"><table:table-row><table:table-cell><text:p>42</text:p></table:table-cell></table:table-row></table:table></office:spreadsheet>'),
    'odp': ('application/vnd.oasis.opendocument.presentation', 'ppt',
            '<office:presentation><draw:page draw:name="Slide1"><draw:frame svg:x="2cm" svg:y="2cm" svg:width="10cm" svg:height="2cm"><draw:text-box><text:p>Hello slide</text:p></draw:text-box></draw:frame></draw:page></office:presentation>'),
}


def opendocument(path, mime, body):
    with zipfile.ZipFile(path, 'w') as z:
        z.writestr(zipfile.ZipInfo('mimetype'), mime)
        z.writestr('content.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-content %s office:version="1.3"><office:body>%s</office:body></office:document-content>' % (NS, body), zipfile.ZIP_DEFLATED)
        z.writestr('meta.xml', META, zipfile.ZIP_DEFLATED)
        z.writestr('META-INF/manifest.xml', '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'
                   '<manifest:file-entry manifest:full-path="/" manifest:media-type="%s"/><manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                   '<manifest:file-entry manifest:full-path="meta.xml" manifest:media-type="text/xml"/></manifest:manifest>' % mime, zipfile.ZIP_DEFLATED)


OPF3 = '''<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="pub-id">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
    <dc:identifier id="pub-id">urn:uuid:12345678-1234-4234-8234-123456789abc</dc:identifier>
    <dc:identifier id="calibre_id">calibre:42</dc:identifier>
    <dc:title id="t1">The Stormy Night</dc:title>
    <meta refines="#t1" property="title-type">main</meta>
    <dc:language>en</dc:language>
    <dc:creator id="cre">Jane Author</dc:creator>
    <meta refines="#cre" property="role" scheme="marc:relators">aut</meta>
    <dc:contributor id="bkp">Mario Rossi</dc:contributor>
    <meta refines="#bkp" property="role" scheme="marc:relators">bkp</meta>
    <dc:publisher>Secret Press</dc:publisher>
    <dc:date>2026-11-04</dc:date>
    <dc:rights>Copyright 2026 Jane Author</dc:rights>
    <dc:description>A sample book.</dc:description>
    <meta property="dcterms:modified">2026-11-05T10:11:12Z</meta>
    <meta property="calibre:timestamp">2026-11-06T08:00:00Z</meta>
    <!-- made on Mario's laptop -->
    <link rel="record" href="https://example.com/record.xml" media-type="application/xml"/>
  </metadata>
  <manifest>
    <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
    <item id="ch1" href="ch1.xhtml" media-type="application/xhtml+xml"/>
  </manifest>
  <spine><itemref idref="ch1"/></spine>
</package>'''

OPF2 = '''<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uuid_id">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
    <dc:title>The Stormy Night</dc:title>
    <dc:creator opf:role="aut" opf:file-as="Author, Jane">Jane Author</dc:creator>
    <dc:contributor opf:role="bkp">Mario Rossi</dc:contributor>
    <dc:identifier id="uuid_id" opf:scheme="uuid">2b2a5d4e-0000-4000-8000-000000000000</dc:identifier>
    <dc:identifier opf:scheme="ISBN">9780000000000</dc:identifier>
    <dc:language>en</dc:language>
    <dc:date>2026-11-04T00:00:00+00:00</dc:date>
    <meta name="calibre:timestamp" content="2026-11-06T08:00:00+00:00"/>
    <meta name="calibre:user_categories" content="{&quot;Secret list&quot;: []}"/>
    <meta name="cover" content="cover-image"/>
  </metadata>
  <manifest>
    <item id="ch1" href="ch1.xhtml" media-type="application/xhtml+xml"/>
    <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
  </manifest>
  <spine toc="ncx"><itemref idref="ch1"/></spine>
</package>'''


def epub(path, opf, opf_path, personal):
    base = os.path.dirname(opf_path) + '/' if '/' in opf_path else ''
    with zipfile.ZipFile(path, 'w') as z:
        z.writestr(zipfile.ZipInfo('mimetype'), 'application/epub+zip')
        z.writestr('META-INF/container.xml', '<?xml version="1.0"?>\n<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
                   '<rootfile full-path="%s" media-type="application/oebps-package+xml"/></rootfiles></container>' % opf_path, zipfile.ZIP_DEFLATED)
        z.writestr(opf_path, opf, zipfile.ZIP_DEFLATED)
        z.writestr(base + 'nav.xhtml', '<?xml version="1.0" encoding="utf-8"?>\n<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>'
                   '<body><nav epub:type="toc"><ol><li><a href="ch1.xhtml">Chapter 1</a></li></ol></nav></body></html>', zipfile.ZIP_DEFLATED)
        z.writestr(base + 'ch1.xhtml', '<?xml version="1.0" encoding="utf-8"?>\n<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Chapter 1</title></head>'
                   '<body><h1>Chapter 1</h1><p>It was a dark and stormy night.</p></body></html>', zipfile.ZIP_DEFLATED)
        if personal:
            z.writestr('iTunesMetadata.plist', '<?xml version="1.0"?><plist><dict><key>apple-id</key><string>mario.rossi@example.com</string>'
                       '<key>purchaseDate</key><string>2026-11-04</string></dict></plist>', zipfile.ZIP_DEFLATED)
            z.writestr('META-INF/calibre_bookmarks.txt', 'encoding=json+base64:\neyJwb3MiOiAiZXB1YmNmaTovLzQifQ==', zipfile.ZIP_DEFLATED)


def main():
    work = tempfile.mkdtemp()
    try:
        for ext, (mime, target, body) in DOCUMENTS.items():
            src = os.path.join(work, 'meta.' + ext)
            opendocument(src, mime, body)
            subprocess.run(['soffice', '--headless', '--convert-to', target, '--outdir', work, src], check=True, stdout=subprocess.DEVNULL)
            shutil.copy(os.path.join(work, 'meta.' + target), os.path.join(FIXTURES, 'meta.' + target))
    finally:
        shutil.rmtree(work)
    with open(os.path.join(FIXTURES, 'meta.doc'), 'rb') as f:
        data = f.read()
    with open(os.path.join(FIXTURES, 'broken.doc'), 'wb') as f:
        f.write(data[:1536])
    epub(os.path.join(FIXTURES, 'meta.epub'), OPF3, 'OEBPS/content.opf', True)
    epub(os.path.join(FIXTURES, 'meta-epub2.epub'), OPF2, 'content.opf', False)
    with open(os.path.join(FIXTURES, 'meta.epub'), 'rb') as f:
        data = f.read()
    with open(os.path.join(FIXTURES, 'broken.epub'), 'wb') as f:
        f.write(data[:600])


if __name__ == '__main__':
    main()
