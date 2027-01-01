# -*- coding: utf-8 -*-
"""
Simuliert die exakte HTTP-Sequenz des Gramps-WebSync-Plugins (Gramps 6.0)
gegen die grampsweb-php-API — inklusive echter TLS-Verifizierung, damit
zusaetzlich der Zertifikats-Pfad der echten Verbindung geprueft wird.
"""
import gzip
import json
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = "https://localhost/grampsweb-php/api/"
USER = "ws_pytest"
PASS = "PyTest!234"

CTX = ssl.create_default_context()  # prueft gegen den Windows-Wurzelspeicher


def call(method, path, body=None, token=None, raw=False):
    req = urllib.request.Request(BASE + path,
                                 data=json.dumps(body).encode() if body is not None else None,
                                 method=method)
    req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(req, context=CTX) as r:
            b = r.read()
            return r.status, (b if raw else json.loads(b or b"null"))
    except urllib.error.HTTPError as e:
        b = e.read()
        try:
            return e.code, (b if raw else json.loads(b or b"null"))
        except Exception:
            return e.code, b


ok = 0
fail = 0


def check(name, cond, detail=""):
    global ok, fail
    if cond:
        ok += 1
        print("  OK    " + name)
    else:
        fail += 1
        print("  FAIL  " + name + (("  [" + str(detail) + "]") if detail else ""))


# 1) Anmeldung (das Plugin nutzt hier Passwort oder Sync-Token)
st, j = call("POST", "token/", {"username": USER, "password": PASS})
check("POST token/ -> 200", st == 200, (st, j))
tok = (j or {}).get("access_token", "")
check("access_token ist JWT (3 Teile)", tok.count(".") == 2, tok[:32])

# 2) Metadaten: Plugin verlangt Major 3, Task-Queue und Baumname
st, md = call("GET", "metadata/", token=tok)
check("GET metadata/ -> 200", st == 200, st)
md = md or {}
check("gramps_webapi.version Major 3",
      str((md.get("gramps_webapi") or {}).get("version", "")).startswith("3"), md)
check("server.task_queue truthy",
      bool(((md.get("server") or {}).get("task_queue"))), md)
check("database.name nicht leer",
      bool((md.get("database") or {}).get("name")), md)
check("locale.lang vorhanden", bool((md.get("locale") or {}).get("lang")), md)

# 3) JSON-Lines-Export (POST -> file_name, GET processed -> JSONL)
st, j = call("POST", "exporters/jsonl/file", {}, token=tok)
check("POST exporters/jsonl/file -> 200", st == 200, (st, j))
jsonl_name = (j or {}).get("file_name", "")
check("jsonl file_name endet auf .jsonl", jsonl_name.endswith(".jsonl"), jsonl_name)
# Nur die erste Zeile lesen (der volle Baum-Export kann sehr gross sein)
jsonl_url = BASE + "exporters/jsonl/file/processed/" + urllib.parse.quote(jsonl_name)
jsonl_req = urllib.request.Request(jsonl_url)
jsonl_req.add_header("Authorization", "Bearer " + tok)
try:
    with urllib.request.urlopen(jsonl_req, context=CTX) as resp:
        st = resp.status
        first_line = resp.readline().decode("utf-8", "replace")
    check("GET jsonl processed -> 200", st == 200, st)
    first_obj = json.loads(first_line)
    check("JSONL: erste Zeile ist JSON-Objekt mit _class/handle",
          isinstance(first_obj, dict) and "_class" in first_obj and "handle" in first_obj, first_obj)
except Exception as e:
    check("GET jsonl processed -> 200", False, e)
    check("JSONL: erste Zeile ist JSON-Objekt mit _class/handle", False, e)

# 4) gramps-Export: POST -> file_name -> GET processed/{name}
st, j = call("POST", "exporters/gramps/file", {}, token=tok)
check("POST exporters/gramps/file -> 200", st == 200, st)
fname = (j or {}).get("file_name", "")
check("file_name endet auf .gramps", fname.endswith(".gramps"), fname)
check("keine 'task'-Angabe in Antwort", "task" not in (j or {}), j)
st, body = call("GET", "exporters/gramps/file/processed/" + urllib.parse.quote(fname),
                token=tok, raw=True)
check("GET processed/{name} -> 200", st == 200, st)
try:
    xml = gzip.decompress(body).decode("utf-8", "replace")
    check("gzip dekodierbar", True)
    check("XML enthaelt <database>", "<database" in xml)
except Exception as e:
    check("gzip dekodierbar", False, e)

# 5) Medienliste (das Plugin fragt fehlende Dateien ab)
st, j = call("GET", "media/?filemissing=1", token=tok)
check("GET media/?filemissing=1 -> 200", st == 200, st)
items = j if isinstance(j, list) else (j or {}).get("objects", [])
check("Medienliste ist Liste", isinstance(items, list), type(items).__name__)

st, _ = call("GET", "media/?filemissing=1")
check("Medienliste ohne Token -> 401", st == 401, st)

# 6) Medien-Download per ?jwt=query-Parameter (wie das Plugin).
#    Auf diesem Server fehlen die Mediendateien moeglicherweise,
#    dann ist 404 die korrekte Antwort — entscheidend ist die Auth-Wirkung.
st, _ = call("GET", "media/O0000/file?jwt=unbekanntes-token", raw=True)
check("Download mit ungueltigem ?jwt= -> 401", st == 401, st)
if items:
    h = items[0].get("handle") or items[0].get("id")
    if h:
        st, body = call("GET", "media/%s/file?jwt=%s" % (h, urllib.parse.quote(tok)), raw=True)
        check("Download mit gueltigem ?jwt= -> 200/404 (Datei ggf. fehlend)",
              st in (200, 404), st)
        if st == 200:
            check("Download liefert Bytes", isinstance(body, bytes) and len(body) > 0,
                  len(body or b""))

# 7) Transaktionen: Plugin sendet ?force=1&background=1
st, j = call("POST", "transactions/?force=1&background=1", [], token=tok)
check("POST transactions/?force=1&background=1 -> 200", st == 200, (st, j))
check("Antwort ist ok", isinstance(j, dict) and (j.get("ok") is True or "error" not in j), j)

# 8) Sync-Token-Lebenszyklus (Optional-Feature "Angemeldet bleiben")
st, j = call("POST", "users/-/access-tokens/sync/tokens", {"label": "PySim"}, token=tok)
check("Sync-Token erstellt -> 201", st == 201, (st, j))
sync_tok = (j or {}).get("token", "")
sid = (j or {}).get("id")
st, j = call("POST", "token/sync/", {"token": sync_tok})
check("POST token/sync/ -> 200", st == 200, (st, j))
new_tok = (j or {}).get("access_token", "")
check("neuer Access-Token erhalten", new_tok.count(".") == 2, new_tok[:32])
if new_tok:
    st, _ = call("GET", "metadata/", token=new_tok)
    check("ausgetauschter Token nutzbar -> 200", st == 200, st)
st, _ = call("DELETE", "users/-/access-tokens/sync/tokens/%s/" % sid, token=tok)
check("Sync-Token widerrufen -> 200", st == 200, st)
st, _ = call("POST", "token/sync/", {"token": sync_tok})
check("widerrufener Sync-Token -> 401", st == 401, st)

print("\nErgebnis: %d OK, %d FAIL" % (ok, fail))
sys.exit(1 if fail else 0)