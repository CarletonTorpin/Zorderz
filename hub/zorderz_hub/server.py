"""There is no plaintext mode. A request that is not a valid envelope from the website gets a bare
400 "rejected" and nothing else. The server refuses to start without its keys, and refuses to
listen anywhere but loopback or a private overlay-network address: the website
reaches it through a tunnel or a reverse proxy the business runs, never an open port.
"""
import ipaddress
import json
import socket
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from . import names, parts
from .envelope import Envelope, EnvelopeError, ReplayCache, b64d, load_secret

TAILNET = ipaddress.ip_network("100.64.0.0/10")


def check_listen(addr):
    ip = ipaddress.ip_address(addr)
    if not (ip.is_loopback or ip in TAILNET):
        raise SystemExit("Refusing to listen on %s: loopback or a private overlay-network address only." % addr)


def make_envelope(cfg):
    keys = [b64d(k) for k in cfg.get("web_public_keys", []) if k]
    if not keys:
        raise SystemExit("No website public key in the hub config (web_public_keys): refusing to start.")
    try:
        secret = load_secret(names.HUB_PARTY)
    except (OSError, ValueError, EnvelopeError):
        raise SystemExit(f"No hub secret key ({names.SECRET_FILE}, mode 0600): restore the saved copy. "
                         "Never make a new one on a working hub: the website would be cut off.")
    return Envelope(names.HUB_PARTY, secret, {names.WEB_PARTY: keys}, replay=ReplayCache())


def finite_or_error(hub, reply):
    """The hub never sends NaN or infinity. PHP's json_decode refuses them, and the site would
    then drop the WHOLE answer without a word. A reply that holds one is replaced here by a plain
    internal error, and the op is named in the audit log and on stderr, so it fails loudly here."""
    try:
        json.dumps(reply, allow_nan=False)
        return reply
    except ValueError:
        op = reply.get("op") if isinstance(reply, dict) else None
        try:
            hub.audit.write(op=op, ok=False, error="non_finite")
        except Exception:
            pass
        print(f"zorderz-hub: refused to send a non-finite number (op {op}); see the audit log.",
              file=sys.stderr, flush=True)
        return {"ok": False, "op": op, "error": {"code": "internal",
                                                 "message": "Something went wrong on the hub."}}


BIG_AT_ONCE = 3                  # requests over the ordinary size that are read at the same time
READ_SECONDS = 30                # how long an ordinary request may take to arrive, and one write or read of the socket
BIG_READ_SECONDS = 30            # how long one of them may take to arrive
LINGER_SECONDS = 2               # how long what is still arriving is read and dropped after an early answer


def make_handler(hub, envelope, max_body, big=None):
    """A request may be up to `max_body` bytes; `big` ({op: bytes}, parts.body_limits) names the ops that may bring
    more, such as a photo. Which op a request is can only be known once its envelope is opened, so its size is checked
    twice: against the largest limit before it is read, and against its own op's afterwards."""
    log_lock = threading.Lock()
    big = {str(op): int(n) for op, n in (big or {}).items() if int(n) > int(max_body)}
    biggest = max([int(max_body)] + list(big.values()))
    # a large request is read before anybody can know whose it is, so only a few are read at a time, each within its
    # time; one more is turned away at once and comes back later
    big_gate = threading.BoundedSemaphore(BIG_AT_ONCE)

    class Handler(BaseHTTPRequestHandler):
        timeout = READ_SECONDS                    # a caller that announces a body and never sends it is let go
        server_version = "hub"
        sys_version = ""
        gate = big_gate                         # for the tests

        def log_message(self, fmt, *args):      # no request lines in stderr
            return

        def _bare(self, code, text=b"rejected"):
            self.send_response(code)
            self.send_header("Content-Type", "text/plain")
            self.send_header("Content-Length", str(len(text)))
            self.end_headers()
            self.wfile.write(text)

        def _turn_away(self, code, text=b"rejected"):
            """An answer given before the request's body was read. What still arrives is dropped for a moment: a
            connection closed on unread bytes is reset, and the answer lost with it."""
            self._bare(code, text)
            try:
                self.connection.shutdown(socket.SHUT_WR)
                self.connection.settimeout(LINGER_SECONDS)
                end, left = time.monotonic() + LINGER_SECONDS, biggest
                while left > 0 and time.monotonic() < end:
                    got = self.rfile.read1(65536)
                    if not got:
                        break
                    left -= len(got)
            except OSError:
                pass

        def _read_in_time(self, length):
            """`length` bytes of body, all of them within READ_SECONDS; raises OSError when they do not come."""
            until, got = time.monotonic() + READ_SECONDS, bytearray()
            try:
                while len(got) < length:
                    self.connection.settimeout(max(0.01, until - time.monotonic()))
                    more = self.rfile.read1(length - len(got))
                    if not more or time.monotonic() > until:
                        raise TimeoutError("the body did not arrive")
                    got += more
            finally:
                self.connection.settimeout(READ_SECONDS)
            return bytes(got)

        def do_GET(self):
            self._bare(404, b"")

        do_PUT = do_DELETE = do_PATCH = do_HEAD = do_GET

        def do_POST(self):
            if self.path != "/v1/rpc":
                return self._bare(404, b"")
            try:
                length = int(self.headers.get("Content-Length", "0"))
            except ValueError:
                return self._bare(400)
            if length <= 0 or length > biggest:
                return self._turn_away(400)
            if length > max_body:
                if not big_gate.acquire(blocking=False):
                    return self._turn_away(503, b"busy")
                try:
                    self.connection.settimeout(BIG_READ_SECONDS)
                    raw = self.rfile.read(length)
                except OSError:
                    return self._bare(400)
                finally:
                    big_gate.release()
            else:
                try:
                    raw = self._read_in_time(length)
                except OSError:
                    return self._bare(400)
            try:
                outer = json.loads(raw)
                if not isinstance(outer, dict):
                    raise ValueError
                inner = envelope.open(outer, names.WEB_PARTY, "request")
                body = inner.get("body")
                if not isinstance(body, dict):
                    raise EnvelopeError("no body")
            except (EnvelopeError, ValueError, TypeError, KeyError):
                with log_lock:
                    hub.audit.write(op="rejected", ok=False)
                return self._bare(400)
            op = body.get("op")
            if length > max_body and length > (big.get(op, 0) if isinstance(op, str) else 0):
                with log_lock:
                    hub.audit.write(op=str(op)[:24], ok=False, error="too_big")
                return self._bare(400)
            body = {k: v for k, v in body.items() if not str(k).startswith("_")}   # hub-internal flags are never taken from outside
            reply = finite_or_error(hub, hub.dispatch(body))
            sealed = json.dumps(envelope.seal(names.WEB_PARTY, "response", reply,
                                              rid=inner["rid"])).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(sealed)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(sealed)

    return Handler


def serve(cfg, hub):
    check_listen(cfg["listen"])
    envelope = make_envelope(cfg)
    handler = make_handler(hub, envelope, int(cfg["limits"]["body_bytes"]), parts.body_limits(cfg))
    httpd = ThreadingHTTPServer((cfg["listen"], int(cfg["port"])), handler)
    httpd.daemon_threads = True
    return httpd
