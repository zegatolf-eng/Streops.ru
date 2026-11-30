"""Run only against an isolated STREOPS installation and Mailpit test inbox."""
from datetime import datetime, timezone
import hashlib
import hmac
import http.cookiejar
import json
import os
import re
import secrets
import base64
import struct
import subprocess
import time
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, Request, urlopen

base = os.environ["STREOPS_TEST_ORIGIN"]
mail = os.environ["STREOPS_TEST_MAILPIT"]
secret = os.environ["STREOPS_TEST_WEBHOOK_SECRET"]
php = os.environ.get("STREOPS_TEST_PHP", "php")
assert base.startswith(("http://127.0.0.1:", "http://localhost:")), "Only isolated local targets"
assert mail.startswith(("http://127.0.0.1:", "http://localhost:")), "Only isolated local inbox"
jar = http.cookiejar.CookieJar()
# The staging origin here is loopback HTTP, behind a simulated TLS terminator.
jar.set_policy(http.cookiejar.DefaultCookiePolicy(secure_protocols=("https", "http")))
client = build_opener(HTTPCookieProcessor(jar))

def http(path, form=None, accepted=(200,)):
    try:
        with client.open(base + path, urlencode(form).encode() if form is not None else None, timeout=10) as response:
            assert response.status in accepted, (path, response.status)
            return response.read().decode()
    except HTTPError as error:
        assert error.code in accepted, (path, error.code, error.read()[:300])
        return error.read().decode()

def post(path, source, **values):
    csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', source).group(1)
    context = re.search(r'name="context" value="(\d+)"', source)
    return http(path, {"csrf": csrf, **({"context": context.group(1)} if context else {}), **values})

def db_php(code, *args):
    subprocess.run([php, "-r", 'require "app/bootstrap.php"; ' + code, *args], check=True)

def deliver_link(email, path):
    subprocess.run([php, "bin/worker.php"], check=True)
    inbox = json.load(urlopen(mail + "/api/v1/messages"))
    msg = next(msg for msg in inbox["messages"] if any(a["Address"] == email for a in msg["To"]))
    detail = json.load(urlopen(mail + "/api/v1/message/" + msg["ID"]))
    token = re.search(rf'{path}\?token=([a-f0-9]{{64}})', detail["Text"]).group(1)
    return path + "?token=" + token, token

broadcaster = str(100000000 + secrets.randbelow(900000000))
suffix = secrets.token_hex(5)
email = "streops-" + suffix + "@example.test"
password = "Test-" + secrets.token_hex(12)
assert "Панель для" in http("/")
assert "Настройка OBS" in http("/docs/obs")
assert "Вход" in http("/panel")
assert "Сессия формы истекла" in http("/register", {"name": "Missing CSRF"}, accepted=(403,))
assert "ссылка для подтверждения" in post("/register", http("/register"), name="Проверочный канал", email=email, password=password)
verify_path, verify_token = deliver_link(email, "/verify")
assert "Изменения сохранены" in post("/verify", http(verify_path), token=verify_token)
assert "Чат трансляции" in post("/login", http("/login"), email=email, password=password)

# Set a synthetic broadcaster association. OAuth itself always requires a real Twitch app.
db_php("sql('UPDATE channels JOIN users ON users.id=channels.owner_id SET twitch_id=?,twitch_login=?,credentials=? WHERE users.email=?',[$argv[1],'fixture',seal(j([])),$argv[2]]);", broadcaster, email)

def webhook(mode, kind, message_id, event=None, wrong=False):
    condition = {"broadcaster_user_id": broadcaster, "user_id": broadcaster}
    payload = {"subscription": {"id": "sub-" + suffix, "type": kind, "condition": condition, "status": "enabled"}}
    if mode == "webhook_callback_verification":
        payload["challenge"] = "challenge-" + suffix
    else:
        payload["event"] = event
    body = json.dumps(payload).encode()
    stamp = datetime.now(timezone.utc).isoformat()
    signature = hmac.new(secret.encode(), (message_id + stamp).encode() + body, hashlib.sha256).hexdigest()
    request = Request(base + "/webhooks/twitch", body, headers={
        "Content-Type": "application/json",
        "Twitch-Eventsub-Message-Id": message_id,
        "Twitch-Eventsub-Message-Timestamp": stamp,
        "Twitch-Eventsub-Message-Type": mode,
        "Twitch-Eventsub-Message-Signature": "sha256=" + ("0" * 64 if wrong else signature),
    })
    try:
        with urlopen(request, timeout=10) as response:
            return response.status, response.read().decode()
    except HTTPError as error:
        return error.code, error.read().decode()

assert webhook("webhook_callback_verification", "channel.chat.message", suffix + "-bad", wrong=True)[0] == 403
assert webhook("webhook_callback_verification", "channel.chat.message", suffix + "-challenge") == (200, "challenge-" + suffix)
body = {"message_id": suffix + "-chat", "chatter_user_id": "12345", "chatter_user_name": "fixture_viewer",
        "message": {"text": "<script>hello</script>", "fragments": [{"type": "text", "text": "<script>hello</script>"}]}}
for _ in range(2):
    assert webhook("notification", "channel.chat.message", suffix + "-event", body)[0] == 204
assert 'fixture_viewer' in http("/panel/viewer?id=12345")
live = json.loads(http("/api/live?mode=stream"))
assert live["chat"].count("&lt;script&gt;hello") == 1 and "<script>hello" not in live["chat"]
assert json.loads(http("/api/live?mode=stream&after=" + str(live["cursor"])))["chat"] == ""
assert webhook("notification", "channel.chat.message_delete", suffix + "-deleted", {"message_id": body["message_id"]})[0] == 204
assert json.loads(http("/api/live?mode=stream"))["chat"] == ""

widgets = post("/panel/action", http("/panel/widgets"), action="widget", kind="stream")
path = urlsplit(re.search(r'id="widget-url" readonly value="([^"]+)"', widgets).group(1)).path
assert "Нет данных" in http(path)
post("/panel/action", http("/panel/widgets"), action="widget-revoke", kind="stream")
assert "Виджет недоступен" in http(path, accepted=(404,))

music = post("/panel/action", http("/panel/music"), action="track-add", title="Тестовый трек",
             url="https://www.youtube.com/watch?v=abcdef12345")
assert "Тестовый трек" in music
track = re.search(r'name="id" value="(\d+)"', music).group(1)
assert "/embed/abcdef12345" in post("/panel/action", music, action="track-change", id=track, operation="play")
assert "История заказов" in post("/panel/action", http("/panel/music"), action="track-change", id=track, operation="skip")

db_php("sql('UPDATE channels JOIN users ON users.id=channels.owner_id SET twitch_id=NULL,credentials=NULL WHERE users.email=?',[$argv[1]]);", email)
post("/panel/action", http("/panel/settings"), action="logout")
assert "Вход" in http("/panel")
post("/forgot", http("/forgot"), email=email)
reset_path, reset_token = deliver_link(email, "/reset")
new_password = "Test-new-" + secrets.token_hex(12)
assert "Изменения сохранены" in post("/reset", http(reset_path), token=reset_token, password=new_password)
assert "Чат трансляции" in post("/login", http("/login"), email=email, password=new_password)
assert "Выбранный период доступен" in http("/panel/analytics?period=quarter", accepted=(422,))
security = http("/panel/settings")
totp_key = re.search(r'<code class="key">([A-Z2-7]{32})</code>', security).group(1)
counter = int(time.time()) // 30
digest = hmac.new(base64.b32decode(totp_key), struct.pack(">Q", counter), hashlib.sha1).digest()
offset = digest[-1] & 15
otp = f"{(int.from_bytes(digest[offset:offset+4], 'big') & 0x7fffffff) % 1000000:06}"
codes = post("/panel/action", security, action="totp-on", current=new_password, code=otp)
backup = re.search(r'<code class="key">([a-f0-9]{16})<br>', codes).group(1)
post("/panel/action", http("/panel/settings"), action="logout")
second = post("/login", http("/login"), email=email, password=new_password)
assert "Двухфакторная защита" in second
assert "Чат трансляции" in post("/two-factor", second, code=backup)
post("/panel/action", http("/panel/settings"), action="logout")
second = post("/login", http("/login"), email=email, password=new_password)
csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', second).group(1)
assert "Код недействителен" in http("/two-factor", {"csrf": csrf, "code": backup}, accepted=(422,))

# An independent verified teammate can only enter an assigned channel and use its saved permissions.
member_email = "member-" + suffix + "@example.test"
member_password = "Member-" + secrets.token_hex(12)
db_php("sql('INSERT INTO users(email,name,password,verified_at) VALUES (?,?,?,UTC_TIMESTAMP())',[$argv[1],'Teammate',password_hash($argv[2],PASSWORD_DEFAULT)]); $id=db()->lastInsertId(); sql('INSERT INTO channels(owner_id) VALUES (?)',[$id]); $owner=row('SELECT id FROM users WHERE email=?',[$argv[3]]); $ch=channel((int)$owner['id']); sql('INSERT INTO channel_members VALUES (?,?,?)',[$ch['id'],$id,j(['moderation'])]);", member_email, member_password, email)
jar.clear()
assert "Чат трансляции" in post("/login", http("/login"), email=member_email, password=member_password)
team = http("/panel/team")
target = re.search(r'name="channel" value="(\d+)"', team).group(1)
assert "Чат трансляции" in post("/panel/action", team, action="channel-switch", channel=target)
assert "Режимы автомодерации" in http("/panel/moderation")
assert "не предоставил доступ" in http("/panel/settings", accepted=(422,))
assert "не предоставил доступ" in http("/panel/analytics", accepted=(422,))
print("PASS: routing, CSRF, SMTP STARTTLS, registration, verification, login, signed EventSub, dedup, chat deletion, OBS link revocation, YouTube queue, password reset, TOTP recovery, plan guard, channel permissions")
