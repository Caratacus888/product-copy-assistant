"""Builds demo/index.html: the browser version, with the same data and styles as the PHP app."""
import json, pathlib
root = pathlib.Path(__file__).resolve().parent.parent
t = (root / "demo/template.html").read_text()
t = t.replace("/*__CSS__*/", (root / "public/style.css").read_text())
for key, f in [("BRANDS", "brands.json"), ("PRODUCTS", "products.json"), ("DEMO", "demo_replies.json")]:
    t = t.replace(f"/*__{key}__*/", json.dumps(json.loads((root / "data" / f).read_text()), ensure_ascii=False))
t = t.replace("/*__CSV__*/", json.dumps((root / "data/sample-batch.csv").read_text(), ensure_ascii=False))
(root / "demo/index.html").write_text(t)
print("built demo/index.html")
