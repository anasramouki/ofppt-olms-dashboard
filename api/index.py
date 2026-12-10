"""
Vercel Python Serverless entrypoint for the OFPPT OLMS Dashboard Demo.

Adapts sandbox/server.py for stateless serverless execution on Vercel:
- Copies bundled sandbox/moodle_ofppt.db to /tmp/moodle_ofppt.db on cold start
  so login audit logs, tickets, and demo user creation work cleanly.
- Uses HMAC-SHA256 signed HttpOnly session cookies so sessions persist across
  stateless serverless invocations without shared in-memory state.
"""

import base64
import hashlib
import hmac
import json
import os
import shutil
import sys
import time
from http import cookies

ROOT_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
SANDBOX_DIR = os.path.join(ROOT_DIR, "sandbox")
if SANDBOX_DIR not in sys.path:
    sys.path.insert(0, SANDBOX_DIR)

# Ensure writable SQLite DB exists in /tmp on serverless cold start.
BUNDLED_DB = os.path.join(SANDBOX_DIR, "moodle_ofppt.db")
TMP_DB = "/tmp/moodle_ofppt.db"
if not os.path.exists(TMP_DB):
    if os.path.exists(BUNDLED_DB):
        shutil.copy2(BUNDLED_DB, TMP_DB)
    else:
        import sqlite3
        import init_moodle_db
        _conn = sqlite3.connect(TMP_DB)
        init_moodle_db.create_schema(_conn)
        init_moodle_db.seed_data(_conn)
        _conn.close()

import server as sb  # noqa: E402

sb.DB_PATH = TMP_DB
COOKIE_SECRET = os.environ.get("OFPPT_SESSION_SECRET", "ofppt_olms_vercel_hmac_secret_2026").encode("utf-8")


def sign_session(sess: dict) -> str:
    payload = base64.urlsafe_b64encode(json.dumps(sess, separators=(",", ":")).encode("utf-8")).decode("ascii")
    sig = hmac.new(COOKIE_SECRET, payload.encode("ascii"), hashlib.sha256).hexdigest()
    return f"{payload}.{sig}"


def verify_session_token(token: str) -> dict | None:
    if "." not in token:
        return None
    payload, sig = token.rsplit(".", 1)
    expected = hmac.new(COOKIE_SECRET, payload.encode("ascii"), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(sig, expected):
        return None
    try:
        sess = json.loads(base64.urlsafe_b64decode(payload.encode("ascii")).decode("utf-8"))
        if sess.get("expires", 0) < time.time():
            return None
        return sess
    except Exception:
        return None


class handler(sb.SandboxHandler):
    """Vercel BaseHTTPRequestHandler subclass using stateless HMAC-signed cookies."""

    def get_session(self) -> dict | None:
        raw_cookie = self.headers.get("Cookie", "")
        if not raw_cookie:
            return None
        jar = cookies.SimpleCookie()
        jar.load(raw_cookie)
        morsel = jar.get(sb.SESSION_COOKIE_NAME)
        if not morsel:
            return None
        return verify_session_token(morsel.value)

    def do_POST(self) -> None:
        # Intercept /api/login to emit stateless HMAC-signed cookie instead of memory dict.
        if self.path.split("?")[0] == "/api/login":
            length = int(self.headers.get("Content-Length", "0") or 0)
            body = self.rfile.read(length) if length > 0 else b"{}"
            try:
                payload = json.loads(body.decode("utf-8"))
            except Exception:
                payload = {}
            username = str(payload.get("username", "")).strip()
            password = str(payload.get("password", ""))
            conn = sb.get_conn()
            try:
                user = conn.execute(
                    "SELECT id, username, password, firstname, lastname, email FROM mdl_user WHERE username = ? AND deleted = 0 AND suspended = 0",
                    (username,),
                ).fetchone()
                if not user or not sb.verify_password(password, user["password"]):
                    conn.execute(
                        "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, 'login_failed', ?, ?)",
                        (username or "empty", self.headers.get("X-Forwarded-For", "vercel"), int(time.time())),
                    )
                    conn.commit()
                    self.send_json({"error": "Identifiant ou mot de passe incorrect."}, status=401)
                    return
                conn.execute(
                    "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, 'login_success', ?, ?)",
                    (user["username"], self.headers.get("X-Forwarded-For", "vercel"), int(time.time())),
                )
                conn.commit()
                profiles = sb.resolve_user_profiles(conn, user["id"])
                if not profiles:
                    self.send_json({"error": "Aucun profil OFPPT autorisé pour ce compte."}, status=403)
                    return
                sess = {
                    "userid": user["id"],
                    "username": user["username"],
                    "fullname": f"{user['firstname']} {user['lastname']}",
                    "profile": profiles[0],
                    "available_profiles": profiles,
                    "expires": int(time.time()) + sb.SESSION_TTL,
                }
                token = sign_session(sess)
                cookie_hdr = f"{sb.SESSION_COOKIE_NAME}={token}; Path=/; HttpOnly; SameSite=Lax; Secure; Max-Age={sb.SESSION_TTL}"
                self.send_json(
                    {
                        "authenticated": True,
                        "user": {
                            "userid": sess["userid"],
                            "username": sess["username"],
                            "fullname": sess["fullname"],
                            "profile": sess["profile"],
                            "profilelabel": sb.PROFILE_LABELS.get(sess["profile"], sess["profile"]),
                            "available_profiles": [
                                {"value": p, "label": sb.PROFILE_LABELS.get(p, p)} for p in profiles
                            ],
                        },
                    },
                    extra_headers=[("Set-Cookie", cookie_hdr)],
                )
            finally:
                conn.close()
            return
        super().do_POST()
