"""One isolated GET per invocation. No shell, browser, cookies or proxy environment."""
import gzip
import http.client
import io
import ipaddress
import json
import re
import resource
import signal
import socket
import ssl
import sys
from urllib.parse import urljoin, urlsplit, quote, urldefrag

import html2text
from bs4 import BeautifulSoup
from soupsieve import SelectorSyntaxError

MAX_DOWNLOAD = 10 * 1024 * 1024
MAX_RESULT = 50 * 1024


class FetchError(Exception):
    pass


def destination(url):
    if not url or len(url) > 4096 or re.search(r'[\x00-\x20\x7f\\]', url):
        raise FetchError("Ungültige URL.")
    parts = urlsplit(url)
    if parts.scheme not in ("http", "https") or not parts.hostname or parts.username is not None:
        raise FetchError("Nur öffentliche HTTP(S)-URLs ohne Zugangsdaten sind erlaubt.")
    host = parts.hostname.encode("idna").decode("ascii")
    if not re.fullmatch(r"[a-zA-Z0-9._:-]+", host) or parts.port == 0:
        raise FetchError("Ungültiger Host oder Port.")
    port = parts.port or (443 if parts.scheme == "https" else 80)
    addresses = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    for _, _, _, _, address in addresses:
        ip = ipaddress.ip_address(address[0])
        if (not ip.is_global or ip.is_multicast or ip.is_reserved or
                (ip.version == 6 and (ip not in ipaddress.ip_network("2000::/3")
                                      or ip.sixtofour or ip.teredo))):
            raise FetchError("Kein Zugriff auf lokale oder nicht öffentliche Adressen.")
    # Keep the original host for TLS and Host; connect only to already validated sockets.
    return parts, host, port, sorted(addresses, key=lambda a: a[0] != socket.AF_INET)


def connect_pinned(addresses):
    for family, kind, proto, _, addr in addresses:
        sock = socket.socket(family, kind, proto)
        try:
            sock.settimeout(30)
            sock.connect(addr)
            return sock
        except OSError:
            sock.close()
    raise FetchError("Verbindung fehlgeschlagen.")


def download(url):
    for _ in range(6):
        url = urldefrag(url).url
        parts, host, port, addresses = destination(url)
        conn = (http.client.HTTPSConnection(host, port, context=ssl.create_default_context())
                if parts.scheme == 'https' else http.client.HTTPConnection(host, port))
        conn._create_connection = lambda *a, **kw: connect_pinned(addresses)
        target = quote(parts.path or "/", safe="/%:@!$&'()*+,;=-._~")
        if parts.query:
            target += "?" + quote(parts.query, safe="/%:@!$&'()*+,;=-._~?")
        try:
            conn.request("GET", target, headers={"User-Agent": "Chat1-WebFetch/1.0",
                         "Accept-Encoding": "gzip", "Cache-Control": "no-cache", "Connection": "close"})
            with conn.getresponse() as response:
                if response.status in (301, 302, 303, 307, 308) and response.getheader("Location"):
                    url = urljoin(url, response.getheader("Location"))
                    continue
                if not 200 <= response.status < 300:
                    raise FetchError(f"HTTP {response.status}")
                mime = response.headers.get_content_type()
                if not (mime.startswith("text/") or mime in ("application/json", "application/xml",
                        "application/xhtml+xml") or mime.endswith(("+json", "+xml"))):
                    raise FetchError("Nur Textinhalte werden unterstützt.")
                if response.length and response.length > MAX_DOWNLOAD:
                    raise FetchError("Download größer als 10 MiB.")
                body = response.read(MAX_DOWNLOAD + 1)
                if len(body) > MAX_DOWNLOAD:
                    raise FetchError("Download größer als 10 MiB.")
                encoding = response.getheader("Content-Encoding", "identity").lower()
                if encoding == "gzip":
                    with gzip.GzipFile(fileobj=io.BytesIO(body)) as gz:
                        body = gz.read(MAX_DOWNLOAD + 1)
                elif encoding != "identity":
                    raise FetchError("Nicht unterstützte HTTP-Komprimierung.")
                if len(body) > MAX_DOWNLOAD:
                    raise FetchError("Entpackter Inhalt größer als 10 MiB.")
                charset = response.headers.get_content_charset() or "utf-8"
                if not re.fullmatch(r"[a-zA-Z0-9_.-]{1,48}", charset):
                    raise FetchError("Ungültige Zeichenkodierung.")
                return url, mime, body.decode(charset, errors="replace")
        finally:
            conn.close()
    raise FetchError("Zu viele Weiterleitungen.")


def render(body, mime, url, args):
    fmt = args.get("format", "markdown")
    if fmt == "raw" or (mime not in ("text/html", "application/xhtml+xml") and fmt != "extract"):
        return body
    soup = BeautifulSoup(body, "lxml")
    if fmt == "extract":
        # CSS matching only: never evaluate code from the page or the selector.
        def matches():
            for node in soup.select(args["selector"]):
                yield {"text": node.get_text(" ", strip=True),
                       "attributes": {k: node[k] for k in args.get("attributes", []) if k in node.attrs}}
        return matches()
    for node in soup.select("script,style,noscript,template,head,svg,[hidden]"):
        node.decompose()
    if fmt == "text":
        return soup.get_text("\n", strip=True)
    converter = html2text.HTML2Text(baseurl=url)
    converter.body_width = 0
    converter.unicode_snob = True
    converter.skip_internal_links = False
    return converter.handle(str(soup.find("main") or soup.find("article") or soup)).strip()


def encode(value):
    # Match PHP JSON_UNESCAPED_UNICODE, including escaped line separators.
    text = json.dumps(value, ensure_ascii=False, separators=(",", ":"))
    return text.replace("\u2028", "\\u2028").replace("\u2029", "\\u2029").encode()


def bounded_result(url, mime, body, args):
    # Budget includes metadata, UTF-8 bytes and JSON escaping. Never split a code point or row.
    offset, limit = args.get("offset", 0), args.get("limit", MAX_RESULT)
    result = {"url": url, "format": args.get("format", "markdown"), "offset": offset,
              "truncated": False}
    content = render(body, mime, url, args)
    if isinstance(content, str):
        result["content"] = content[offset:offset + limit]
        if len(encode(result)) > limit:
            lo, hi = 0, len(result["content"])
            while lo < hi:
                mid = (lo + hi + 1) // 2
                sample = dict(result, content=content[offset:offset + mid], truncated=True,
                              next_offset=offset + mid)
                if len(encode(sample)) <= limit:
                    lo = mid
                else:
                    hi = mid - 1
            if not lo:
                raise FetchError("Limit zu klein für die Ausgabe.")
            result.update(content=content[offset:offset + lo], truncated=True, next_offset=offset + lo)
    else:
        result["matches"] = []
        used = len(encode(result))
        for index, row in enumerate(content):
            if index < offset:
                continue
            used += len(encode(row)) + 1
            if used + 32 > limit:
                if not result["matches"]:
                    raise FetchError("Treffer zu groß. Bitte engeren Selektor oder größeres Limit wählen.")
                result.update(truncated=True, next_offset=index)
                break
            result["matches"].append(row)
    if len(encode(result)) > limit:
        raise FetchError("Limit zu klein für die Ausgabe.")
    return result


def timeout(*_):
    raise FetchError("Zeitlimit von 30 Sekunden erreicht.")


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_AS, (512 * 1024**2, 512 * 1024**2))
    resource.setrlimit(resource.RLIMIT_CPU, (20, 21))
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(30)
    try:
        request = json.load(sys.stdin)
        output = bounded_result(*download(request["url"]), request)
    except FetchError as exc:
        output = {"error": str(exc)}
    except SelectorSyntaxError:
        output = {"error": "Ungültiger CSS-Selektor."}
    except (OSError, http.client.HTTPException, EOFError, ValueError, LookupError, RecursionError, MemoryError):
        output = {"error": "Abruf oder Verarbeitung der Webseite fehlgeschlagen."}
    sys.stdout.buffer.write(encode(output))
