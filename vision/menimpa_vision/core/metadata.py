"""Pembuat & penyemat metadata ekspor Menimpa (ARSITEKTUR §4.4, PRD US-16).

Menyematkan XMP + EXIF (JPG) atau XMP iTXt + tEXt (PNG) tanpa dependensi biner eksternal.
Tidak pernah menyertakan path lokal, nama pengguna, ID mesin, atau GPS.
"""

from __future__ import annotations

import io
import struct
from datetime import UTC, datetime
from xml.sax.saxutils import escape

import piexif
from PIL import Image
from PIL.PngImagePlugin import PngInfo

DESCRIPTION = "Diedit dengan Menimpa (editor meme). Bukan foto/berita asli."
DIGITAL_SOURCE_TYPE = (
    "http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia"
)
XMP_APP1_HEADER = b"http://ns.adobe.com/xap/1.0/\x00"


def build_xmp(
    app_version: str,
    *,
    label_visible: bool,
    schema_version: int = 1,
    modify_date: datetime | None = None,
) -> str:
    """Bangun dokumen XMP RDF/XML sesuai ARSITEKTUR §4.4."""
    dt = (modify_date or datetime.now(UTC)).astimezone(UTC)
    iso = dt.strftime("%Y-%m-%dT%H:%M:%SZ")
    creator = escape(f"Menimpa {app_version}", {'"': "&quot;"})
    desc = escape(DESCRIPTION)
    src_type = escape(DIGITAL_SOURCE_TYPE)
    label_str = "true" if label_visible else "false"

    return (
        '<?xpacket begin="\ufeff" id="W5M0MpCehiHzreSzNTczkc9d"?>\n'
        '<x:xmpmeta xmlns:x="adobe:ns:meta/">\n'
        ' <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">\n'
        '  <rdf:Description rdf:about=""\n'
        '    xmlns:xmp="http://ns.adobe.com/xap/1.0/"\n'
        '    xmlns:dc="http://purl.org/dc/elements/1.1/"\n'
        '    xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"\n'
        '    xmlns:stEvt="http://ns.adobe.com/xap/1.0/sType/ResourceEvent#"\n'
        '    xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"\n'
        '    xmlns:menimpa="https://menimpa.local/ns/1.0/"\n'
        f'    xmp:CreatorTool="{creator}"\n'
        f'    xmp:ModifyDate="{iso}"\n'
        f'    Iptc4xmpExt:DigitalSourceType="{src_type}"\n'
        f'    menimpa:labelVisible="{label_str}"\n'
        f'    menimpa:schemaVersion="{int(schema_version)}">\n'
        "   <dc:description>\n"
        "    <rdf:Alt>\n"
        f'     <rdf:li xml:lang="x-default">{desc}</rdf:li>\n'
        "    </rdf:Alt>\n"
        "   </dc:description>\n"
        "   <xmpMM:History>\n"
        "    <rdf:Seq>\n"
        '     <rdf:li rdf:parseType="Resource">\n'
        '      <stEvt:action>edited</stEvt:action>\n'
        f"      <stEvt:softwareAgent>{creator}</stEvt:softwareAgent>\n"
        f"      <stEvt:when>{iso}</stEvt:when>\n"
        "     </rdf:li>\n"
        "    </rdf:Seq>\n"
        "   </xmpMM:History>\n"
        "  </rdf:Description>\n"
        " </rdf:RDF>\n"
        "</x:xmpmeta>\n"
        '<?xpacket end="w"?>'
    )


def _inject_jpeg_xmp(jpeg_bytes: bytes, xmp_str: str) -> bytes:
    """Sisipkan segmen APP1 XMP tepat setelah SOI (\\xff\\xd8) pada berkas JPEG."""
    if not jpeg_bytes.startswith(b"\xff\xd8"):
        raise ValueError("Bukan berkas JPEG yang valid.")
    payload = XMP_APP1_HEADER + xmp_str.encode("utf-8")
    length = len(payload) + 2
    if length > 65535:
        raise ValueError("Ukuran XMP melebihi batas segmen APP1 JPEG.")
    segment = b"\xff\xe1" + struct.pack(">H", length) + payload
    return jpeg_bytes[:2] + segment + jpeg_bytes[2:]


def encode_png_with_metadata(
    image: Image.Image,
    *,
    app_version: str,
    label_visible: bool,
    schema_version: int = 1,
) -> bytes:
    """Encode gambar ke PNG dengan chunk iTXt XMP dan tEXt Software/Comment."""
    xmp = build_xmp(app_version, label_visible=label_visible, schema_version=schema_version)
    pnginfo = PngInfo()
    pnginfo.add_itxt("XML:com.adobe.xmp", xmp)
    pnginfo.add_text("Software", f"Menimpa {app_version}")
    pnginfo.add_text("Comment", DESCRIPTION)

    rgb_or_rgba = image.convert("RGBA") if image.mode in ("RGBA", "LA", "P") else image.convert("RGB")
    buf = io.BytesIO()
    rgb_or_rgba.save(buf, format="PNG", pnginfo=pnginfo, optimize=False)
    return buf.getvalue()


def encode_jpeg_with_metadata(
    image: Image.Image,
    *,
    quality: int = 90,
    app_version: str,
    label_visible: bool,
    schema_version: int = 1,
) -> bytes:
    """Encode gambar ke JPEG dengan EXIF (Software, ImageDescription) dan segmen APP1 XMP."""
    xmp = build_xmp(app_version, label_visible=label_visible, schema_version=schema_version)
    exif_dict = {
        "0th": {
            piexif.ImageIFD.Software: f"Menimpa {app_version}".encode(),
            piexif.ImageIFD.ImageDescription: DESCRIPTION.encode(),
        }
    }
    exif_bytes = piexif.dump(exif_dict)

    buf = io.BytesIO()
    image.convert("RGB").save(buf, format="JPEG", quality=int(quality), subsampling=0, exif=exif_bytes)
    return _inject_jpeg_xmp(buf.getvalue(), xmp)
