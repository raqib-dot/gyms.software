import hashlib
import io
import json
from datetime import datetime, timezone
from html.parser import HTMLParser
from pathlib import Path
from urllib.request import Request, urlopen

from PIL import Image


class MetadataParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.meta = {}
        self.in_title = False
        self.title = ""

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "title":
            self.in_title = True
        if tag == "meta":
            self.meta[attrs.get("name", attrs.get("property", ""))] = attrs.get("content", "")

    def handle_endtag(self, tag):
        if tag == "title":
            self.in_title = False

    def handle_data(self, text):
        if self.in_title:
            self.title += text


base = Path(__file__).parent
expected = json.loads((base / "metadata.json").read_text(encoding="utf-8"))
origin = "https://premiumfitness.one"
results = []
for path in ["/", "/en", "/en/facilities", "/en/memberships", "/en/contact"]:
    with urlopen(Request(origin + path, headers={"User-Agent": "Mozilla/5.0"}), timeout=30) as response:
        assert response.status == 200
        parser = MetadataParser()
        parser.feed(response.read().decode("utf-8-sig"))
        meta = parser.meta
        image_url = meta["og:image"]
        assert image_url.split("?")[0] == origin + expected["image"]
        assert meta["twitter:image"] == image_url
        assert meta["og:image:alt"] == expected["image_alt"]
        assert (meta["og:image:width"], meta["og:image:height"]) == ("1200", "630")
        assert meta["twitter:card"] == "summary_large_image"
        if path in ["/", "/en"]:
            assert parser.title == expected["title"]
            for key in ["description", "keywords"]:
                assert meta[key] == expected[key]
            for network in ["og", "twitter"]:
                assert meta[network + ":title"] == expected["title"]
                assert meta[network + ":description"] == expected["description"]
        else:
            assert parser.title != expected["title"]
            assert meta["description"] != expected["description"]
        results.append({"url": response.url, "status": response.status, "title": parser.title,
                        "description": meta["description"], "keywords": meta["keywords"],
                        "og_image": image_url, "twitter_image": meta["twitter:image"]})

with urlopen(Request(image_url, headers={"User-Agent": "Mozilla/5.0"}), timeout=30) as response:
    image_bytes = response.read()
    assert response.status == 200
    assert response.headers.get_content_type() == "image/jpeg"
image = Image.open(io.BytesIO(image_bytes))
assert image.size == (1200, 630)
assert image.format == "JPEG"
image_digest = hashlib.sha256(image_bytes).hexdigest()
assert image_digest == hashlib.sha256((base / Path(expected["image"]).name).read_bytes()).hexdigest()
result = {"verified_at": datetime.now(timezone.utc).isoformat(), "pages": results,
          "image": {"url": image_url, "status": 200, "dimensions": list(image.size),
                    "format": image.format, "bytes": len(image_bytes), "sha256": image_digest}}
(base / "live-verification.json").write_text(json.dumps(result, indent=2), encoding="utf-8")
print(json.dumps(result, indent=2))
