"""Run one local conversion in an isolated temporary working directory."""

import ctypes
import ctypes.util
import errno
from hashlib import sha256
from pathlib import Path
import os
import resource
import socket
import subprocess
import sys
from xml.etree import ElementTree
from zipfile import ZipFile


MODEL_HASH = "309c8469258dda742793dce0ebea8e6dd393174f89934733ecc8b14c76f4ddd8"
MAX_BYTES = 24 * 1024 * 1024


class Unavailable(Exception):
    pass


class InvalidInput(Exception):
    pass


def prohibit_network():
    """Deny network sockets for the worker and all child processes."""
    library = ctypes.util.find_library("seccomp")
    if not library:
        raise Unavailable("libseccomp is required")
    seccomp = ctypes.CDLL(library)

    class ArgumentComparison(ctypes.Structure):
        _fields_ = [("arg", ctypes.c_uint), ("op", ctypes.c_int),
                    ("datum_a", ctypes.c_uint64), ("datum_b", ctypes.c_uint64)]

    seccomp.seccomp_init.argtypes = [ctypes.c_uint32]
    seccomp.seccomp_init.restype = ctypes.c_void_p
    seccomp.seccomp_syscall_resolve_name.argtypes = [ctypes.c_char_p]
    seccomp.seccomp_rule_add_array.argtypes = [
        ctypes.c_void_p, ctypes.c_uint32, ctypes.c_int, ctypes.c_uint,
        ctypes.POINTER(ArgumentComparison),
    ]
    seccomp.seccomp_load.argtypes = [ctypes.c_void_p]
    seccomp.seccomp_release.argtypes = [ctypes.c_void_p]
    context = seccomp.seccomp_init(0x7FFF0000)  # SCMP_ACT_ALLOW
    if not context:
        raise Unavailable("cannot initialize seccomp")
    try:
        deny = 0x00050000 | errno.EPERM  # SCMP_ACT_ERRNO
        non_unix = ArgumentComparison(0, 1, socket.AF_UNIX, 0)  # SCMP_CMP_NE
        for name in (b"socket", b"socketpair"):
            syscall = seccomp.seccomp_syscall_resolve_name(name)
            if syscall < 0 or seccomp.seccomp_rule_add_array(context, deny, syscall, 1, ctypes.byref(non_unix)):
                raise Unavailable("cannot install socket rule")
        if seccomp.seccomp_load(context):
            raise Unavailable("cannot enforce network rules")
    finally:
        seccomp.seccomp_release(context)


def run(*args):
    try:
        subprocess.run(args, check=True, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    except FileNotFoundError as error:
        raise Unavailable(args[0]) from error


def validate_ooxml(source, part):
    with ZipFile(source) as document:
        entries = document.infolist()
        if len(entries) > 2000 or sum(entry.file_size for entry in entries) > 64 * 1024 * 1024:
            raise InvalidInput("OOXML archive exceeds limits")
        names = {entry.filename for entry in entries}
        if part not in names or "[Content_Types].xml" not in names:
            raise InvalidInput("wrong OOXML document type")
        blocked = ("vbaproject", "externallinks/", "embeddings/", "activex/")
        for entry in entries:
            name = entry.filename.lower()
            if any(part in name for part in blocked):
                raise InvalidInput("active or external document content")
            if name.endswith(".rels"):
                if entry.file_size > 1024 * 1024:
                    raise InvalidInput("relationship list exceeds limits")
                relationships = ElementTree.fromstring(document.read(entry))
                for link in relationships:
                    if link.get("TargetMode") == "External" and not link.get("Type", "").endswith("/hyperlink"):
                        raise InvalidInput("external document content")


def office_pdf(source):
    validate_ooxml(source, "word/document.xml" if source.suffix == ".docx" else "xl/workbook.xml")
    profile = (Path.cwd() / "profile").as_uri()
    run(os.environ["SPAD_SOFFICE"], "-env:UserInstallation=" + profile, "--headless",
        "--convert-to", "pdf", "--outdir", str(Path.cwd()), str(source))


def pdf_docx(source, target):
    import pymupdf
    from pdf2docx import Converter

    with pymupdf.open(source) as document:
        if document.needs_pass or document.page_count > 40:
            raise InvalidInput("encrypted PDF or more than 40 pages")
        if not any(page.get_text().strip() for page in document):
            raise InvalidInput("PDF requires a text layer")
    converter = Converter(str(source))
    try:
        converter.convert(str(target))
    finally:
        converter.close()


def background(source, target):
    model = Path(os.environ["U2NET_HOME"]) / "u2netp.onnx"
    if not model.is_file() or model.stat().st_size > 5 * 1024 * 1024 or sha256(model.read_bytes()).hexdigest() != MODEL_HASH:
        raise Unavailable("local u2netp model missing or invalid")

    import numpy as np
    import onnxruntime as ort
    from PIL import Image, ImageChops

    pixels = photo(source)
    sample = pixels.convert("RGB").resize((320, 320), Image.Resampling.LANCZOS)
    rgb = np.asarray(sample, dtype=np.float32)
    rgb /= max(float(rgb.max()), 1e-6)
    mean = np.asarray([0.485, 0.456, 0.406], dtype=np.float32)
    deviation = np.asarray([0.229, 0.224, 0.225], dtype=np.float32)
    tensor = np.ascontiguousarray(((rgb - mean) / deviation).transpose(2, 0, 1)[None])

    options = ort.SessionOptions()
    options.intra_op_num_threads = 1
    options.inter_op_num_threads = 1
    session = ort.InferenceSession(str(model), sess_options=options, providers=["CPUExecutionProvider"])
    prediction = session.run([session.get_outputs()[0].name], {session.get_inputs()[0].name: tensor})[0][0, 0]
    minimum, maximum = float(prediction.min()), float(prediction.max())
    if not np.isfinite(prediction).all() or maximum <= minimum:
        raise InvalidInput("model did not produce a meaningful alpha mask")
    alpha = ((prediction - minimum) * (255 / (maximum - minimum))).clip(0, 255).astype(np.uint8)
    mask = Image.fromarray(alpha).resize(pixels.size, Image.Resampling.LANCZOS)
    pixels.putalpha(ImageChops.multiply(pixels.getchannel("A"), mask))
    pixels.save(target)


def photo(source):
    from PIL import Image, ImageOps

    with Image.open(source) as image:
        if image.format not in ("PNG", "JPEG") or image.width * image.height > 12_000_000:
            raise InvalidInput("invalid image or dimensions")
        return ImageOps.exif_transpose(image).convert("RGBA")


def enhance(source, target):
    from PIL import ImageFilter, ImageOps

    image = photo(source)
    rgb = ImageOps.autocontrast(image.convert("RGB"), cutoff=0.5, preserve_tone=True)
    rgb = rgb.filter(ImageFilter.UnsharpMask(radius=1.4, percent=75, threshold=4))
    rgb.putalpha(image.getchannel("A"))
    rgb.save(target)


def edit_region(source, target, operation, options):
    from PIL import Image, ImageColor, ImageOps

    image = photo(source)
    x, y, width, height = map(int, options[:4])
    if min(x, y) < 0 or min(width, height) < 2 or x + width > image.width or y + height > image.height:
        raise InvalidInput("region falls outside the image")

    box = (x, y, x + width, y + height)
    if operation == "inpaint":
        import cv2
        import numpy as np

        if width * height > image.width * image.height / 4:
            raise InvalidInput("object removal is limited to a quarter of the image")
        cv2.setNumThreads(1)
        mask = np.zeros((image.height, image.width), dtype=np.uint8)
        mask[y:y+height, x:x+width] = 255
        rgb = np.array(image.convert("RGB"))
        result = Image.fromarray(cv2.inpaint(rgb, mask, 4, cv2.INPAINT_TELEA))
        result.putalpha(image.getchannel("A"))
        result.save(target)
    else:
        patch = image.crop(box)
        color = ImageColor.getrgb(options[4])
        result = ImageOps.colorize(patch.convert("L"), "black", "white", color)
        result.putalpha(patch.getchannel("A"))
        image.paste(result, (x, y))
        image.save(target)


def ocr(source, target, language):
    from PIL import Image

    if language not in ("fas", "eng", "fas+eng"):
        raise InvalidInput("unsupported OCR language")
    data = Path(os.environ["SPAD_TESSDATA"])
    if any(not (data / f"{code}.traineddata").is_file() for code in language.split("+")):
        raise Unavailable("Tesseract Persian and English data are required")
    image = photo(source)
    canvas = Image.new("RGB", image.size, "white")
    canvas.paste(image, mask=image.getchannel("A"))
    canvas.save("ocr.png", dpi=(300, 300))
    run(os.environ["SPAD_TESSERACT"], "ocr.png", target.stem, "--tessdata-dir", str(data),
        "-l", language, "--psm", "3")
    text = target.read_text(encoding="utf-8").strip()
    if not text:
        raise InvalidInput("no readable text in image")
    target.write_text(text + "\n", encoding="utf-8")


def photo_video(source, target, motion):
    from PIL import Image, ImageOps

    if motion not in ("zoom-in", "zoom-out"):
        raise InvalidInput("unknown camera motion")
    image = photo(source)
    image = ImageOps.contain(image, (2560, 1440))
    canvas = Image.new("RGB", (2560, 1440), "#171717")
    canvas.paste(image, ((canvas.width - image.width) // 2, (canvas.height - image.height) // 2),
                 mask=image.getchannel("A"))
    canvas.save("frame.png")
    zoom = "1+0.12*on/119" if motion == "zoom-in" else "1.12-0.12*on/119"
    animation = f"zoompan=z={zoom}:x=iw/2-iw/zoom/2:y=ih/2-ih/zoom/2:d=120:s=1280x720:fps=24"
    run(os.environ["SPAD_FFMPEG"], "-nostdin", "-hide_banner", "-loglevel", "error",
        "-threads", "1", "-i", "frame.png", "-filter_threads", "1", "-vf", animation, "-an",
        "-c:v", "libx264", "-threads", "2", "-preset", "veryfast", "-pix_fmt", "yuv420p",
        "-movflags", "+faststart", str(target))


def heic_jpg(source, target):
    from PIL import Image, ImageOps
    from pillow_heif import register_heif_opener

    register_heif_opener(decode_threads=1, thumbnails=False)
    with Image.open(source) as image:
        if image.format != "HEIF" or image.width * image.height > 24_000_000:
            raise InvalidInput("invalid HEIC or dimensions")
        ImageOps.exif_transpose(image).convert("RGB").save(target, quality=92)


def dwg(source, target):
    dxf = Path("drawing.dxf") if target.suffix == ".pdf" else target
    run(os.environ["SPAD_DWG2DXF"], "-o", str(dxf), str(source))
    if not dxf.is_file():
        raise InvalidInput("DWG decoder did not produce a drawing")
    if target.suffix == ".pdf":
        import ezdxf
        import matplotlib
        matplotlib.use("Agg")
        import matplotlib.pyplot as plt
        from ezdxf.addons.drawing import Frontend, RenderContext
        from ezdxf.addons.drawing.matplotlib import MatplotlibBackend

        drawing = ezdxf.readfile(dxf)
        figure = plt.figure(figsize=(11.69, 8.27))
        axis = figure.add_axes([0.03, 0.03, 0.94, 0.94])
        Frontend(RenderContext(drawing), MatplotlibBackend(axis)).draw_layout(drawing.modelspace())
        figure.savefig(target, format="pdf")
        plt.close(figure)


def main():
    operation, source_file, target_file, *options = sys.argv[1:]
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_BYTES, MAX_BYTES))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    if operation != "office-pdf":
        resource.setrlimit(resource.RLIMIT_AS, (3 * 1024**3, 3 * 1024**3))
    prohibit_network()
    source, target = Path(source_file), Path(target_file)
    if operation == "background":
        background(source, target)
    elif operation in ("inpaint", "recolor"):
        edit_region(source, target, operation, options)
    elif operation == "enhance":
        enhance(source, target)
    elif operation == "ocr":
        ocr(source, target, options[0])
    elif operation == "photo-video":
        photo_video(source, target, options[0])
    elif operation == "pdf-docx":
        pdf_docx(source, target)
    elif operation == "office-pdf":
        office_pdf(source)
    elif operation == "heic-jpg":
        heic_jpg(source, target)
    elif operation == "dwg":
        dwg(source, target)

    if not target.is_file() or not 0 < target.stat().st_size <= MAX_BYTES:
        raise InvalidInput("no valid output")


if __name__ == "__main__":
    try:
        main()
    except (Unavailable, ImportError):
        sys.exit(69)
    except Exception:
        sys.exit(65)
