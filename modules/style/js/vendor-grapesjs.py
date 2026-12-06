"""Refresh the checked-in GrapesJS browser assets from its npm distribution."""
import base64
import hashlib
import json
import pathlib
import sys
import tarfile

VERSION = "0.23.9"
INTEGRITY = "YUJEETGQDSsz8pSyJCj68EPgYKThDZNoNA9+Lu10/XP/7no86gmKdS+F6kEyL49Yf8H1+KARIvH4K+1acXto3Q=="

archive = pathlib.Path(sys.argv[1])
with archive.open("rb") as stream:
    digest = base64.b64encode(hashlib.file_digest(stream, "sha512").digest()).decode()
if digest != INTEGRITY:
    sys.exit("Unexpected GrapesJS archive integrity")

directory = pathlib.Path(__file__).resolve().parent
with tarfile.open(archive) as package:
    def read(path):
        return package.extractfile("package/" + path).read()

    version = json.loads(read("package.json"))["version"]
    if version != VERSION:
        sys.exit("Unexpected GrapesJS package version")

    (directory / "GRAPESJS-LICENSE.txt").write_bytes(read("LICENSE"))
    (directory / "dist" / "grapes.min.js").write_bytes(read("dist/grapes.min.js"))
    css = read("dist/css/grapes.min.css").decode("utf-8")
    (directory / "dist" / "grapes-css.js").write_text("export default " + json.dumps(css) + ";\n", encoding="utf-8")
