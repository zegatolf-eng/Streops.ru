"""Run only against an isolated STREOPS installation with fixture OAuth credentials."""
from datetime import datetime, timezone
import hashlib
import hmac
import http.cookiejar as cookies
import json
import os
import re
import secrets
import subprocess
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request, urlopen

base = os.environ["STREOPS_TEST_ORIGIN"]
secret = os.environ["STREOPS_TEST_WEBHOOK_SECRET"]
php = os.environ.get("STREOPS_TEST_PHP", "php")
assert base.startswith(("http://127.0.0.1:", "http://localhost:")), "Only isolated local targets"
session_dir = os.environ["STREOPS_TEST_SESSION_DIR"]
jar = cookies.CookieJar()
# The staging origin here is loopback HTTP, behind a simulated TLS terminator.
jar.set_policy(cookies.DefaultCookiePolicy(secure_protocols=("https", "http")))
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

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def fixture_session(twitch_id, login, bind=False):
    script = """require 'app/bootstrap.php'; require 'app/twitch_login.php';
    session_save_path($argv[1]);
    $record=twitchLocalAccount($argv[2],$argv[3],$argv[3]);
    if ($argv[4]==='1') bindSignedInTwitchChannel((int)$record['id'],['id'=>$argv[2],'login'=>$argv[3],'credentials'=>seal(j([]))]);
    startSession();
    $_SESSION['uid']=(int)$record['id'];
    $_SESSION['sid']=token();
    sql('INSERT INTO sessions (id,user_id) VALUES (?,?)',[$_SESSION['sid'],$_SESSION['uid']]);
    echo session_id();"""
    session_id = subprocess.check_output([php, "-r", script, session_dir, twitch_id, login, '1' if bind else '0'], text=True)
    host = urlsplit(base).hostname
    jar.clear()
    jar.set_cookie(cookies.Cookie(0, "streops", session_id, None, False, host, False, False, "/", True, False, None, True, None, None, {}))

broadcaster = str(100000000 + secrets.randbelow(900000000))
suffix = secrets.token_hex(5)
owner_login = "fixture_" + suffix
with client.open(base + "/") as response:
    headers=response.headers
    cookie=headers.get("Set-Cookie","").lower()
    assert all(v in cookie for v in ("secure","httponly","samesite=lax"))
    assert "default-src 'self'" in headers["Content-Security-Policy"]
    assert headers["X-Content-Type-Options"]=="nosniff"
    assert headers["Strict-Transport-Security"].startswith("max-age=")
    assert "camera=()" in headers["Permissions-Policy"]
    assert "Access-Control-Allow-Origin" not in headers
    assert "X-Powered-By" not in headers
assert "Панель для" in http("/")
assert "Настройка OBS" in http("/docs/obs")
assert "Войти через Twitch" in http("/panel")
assert "Войти через Twitch" in http("/register", {"name": "Legacy"})
assert "Войти через Twitch" in http("/login", {"email": "fixture@example.test", "password": "Legacy-disabled"})
assert "Сессия формы истекла" in http("/login/twitch", {}, accepted=(403,))
assert 'href="/login/twitch"' in http("/login")
oauth = build_opener(HTTPCookieProcessor(jar), NoRedirect())
try:
    oauth.open(base + "/login/twitch")
    raise AssertionError("Expected Twitch redirect")
except HTTPError as error:
    assert error.code == 303
    assert error.headers["Location"].startswith("https://id.twitch.tv/oauth2/authorize?")
    scopes = parse_qs(urlsplit(error.headers["Location"]).query)["scope"][0].split()
    assert {"openid", "user:read:chat", "user:write:chat", "channel:bot"} <= set(scopes)
assert "отменён или истёк" in http("/oauth/twitch/callback?state=wrong&code=fake", accepted=(422,))

fixture_session(broadcaster, owner_login, bind=True)
panel = http("/panel")
initial_music=http("/api/live?mode=music")
version=json.loads(initial_music)["musicVersion"]
same_music=http("/api/live?mode=music&musicVersion="+version)
assert "music" not in json.loads(same_music)
assert len(same_music)<len(initial_music)
print("Music payload bytes",len(initial_music.encode()),len(same_music.encode()))
assert "Чат трансляции" in panel and "@" + owner_login in panel
assert "Подключите Twitch, чтобы получать сообщения" not in panel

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
assert live["chat"].count("<p>&lt;script&gt;hello") == 1 and "<script>hello" not in live["chat"]
assert json.loads(http("/api/live?mode=stream&after=" + str(live["cursor"])))["chat"] == ""
assert webhook("notification", "channel.chat.message_delete", suffix + "-deleted", {"message_id": body["message_id"]})[0] == 204
assert json.loads(http("/api/live?mode=stream"))["chat"] == ""

# Simulate the acknowledged Send Chat Message response, then replay its real-time event.
sent = suffix + "-own"
db_php("""require ROOT.'/app/panel.php'; require ROOT.'/app/emotes.php';
$ch=row('SELECT * FROM channels WHERE twitch_id=?',[$argv[1]]);
$channel=normalizeSevenSet([['id'=>'01G3WEGZN0000ET2J0MQP5YJ0G','name'=>'5Head','flags'=>0]]);
$global=normalizeSevenSet([['id'=>'01FE3XY508000AA32JP519W2EW','name'=>'PETPET','flags'=>1],['id'=>'01GGD5PJA8000FH13S498E9D8X','name'=>'Clap!','flags'=>0]]);
setPref($ch,'emotes',['items'=>$channel]);
file_put_contents(SEVEN_GLOBAL_CACHE,j(['items'=>$global,'checked'=>time()]));
recordSentChat($ch,$argv[2],$argv[3]);
""", broadcaster, sent, "5Head PETPET Clap! (5Head)")
live = json.loads(http("/api/live?mode=stream"))
assert 'data-set="channel"' in live["picker"] and 'data-set="global"' in live["picker"]
assert 'data-emote="Clap!"' in live["picker"]
assert "seven-stack" in live["chat"] and 'alt="5Head"' in live["chat"]
assert '(<' in live["chat"]
assert "picker" not in json.loads(http("/api/live?mode=stream&catalog=" + live["catalog"]))
delivery = {"message_id": sent, "chatter_user_id": broadcaster, "chatter_user_name": owner_login,
            "message": {"text": "5Head PETPET Clap! (5Head)", "fragments": [{"type": "text", "text": "5Head PETPET Clap! (5Head)"}]}}
for event_key in (suffix + "-own-delivery", suffix + "-own-delivery-replay"):
    assert webhook("notification", "channel.chat.message", event_key, delivery)[0] == 204
live = json.loads(http("/api/live?mode=stream"))
assert live["chat"].count('data-message="' + sent + '"') == 1
db_php("$r=row('SELECT data FROM events WHERE provider_id=?',[$argv[1]]); if (isset(data($r['data'])['streops_sent'])) exit(1);", sent)

widgets = post("/panel/action", http("/panel/widgets"), action="widget", kind="stream")
path = urlsplit(re.search(r'id="widget-url" readonly value="([^"]+)"', widgets).group(1)).path
assert "Нет данных" in http(path)
post("/panel/action", http("/panel/widgets"), action="widget-revoke", kind="stream")
assert "Виджет недоступен" in http(path, accepted=(404,))

# Seed one approved audio order without contacting a third-party service.
db_php("require ROOT.'/app/panel.php'; ytVerdict('abc123abc12',true);$owner=row('SELECT c.id FROM channels c JOIN twitch_accounts t ON c.owner_id=t.user_id WHERE t.twitch_id=?',[$argv[1]]); sql('INSERT INTO tracks(channel_id,title,url,video_id,position) VALUES (?,?,?,?,1)',[$owner['id'],'Тестовый трек','yt:abc123abc12','abc123abc12']);", broadcaster)
music = http("/panel/music")
assert "Тестовый трек" in music
track = re.search(r'name="id" value="(\d+)"', music).group(1)
playing = post("/panel/action", music, action="track-change", id=track, operation="play")
assert 'class="yt-stage"' in playing and 'data-video="abc123abc12"' in playing and 'class="track-art"' in playing
assert '<iframe' not in playing and 'listen-here' not in playing and 'audio controls' not in playing
assert playing.count("data-scope=")==2 and "data-seek" in playing
assert "История заказов" in post("/panel/action", http("/panel/music"), action="track-change", id=track, operation="skip")

db_php("sql('UPDATE channels SET twitch_id=NULL,credentials=NULL WHERE twitch_id=?',[$argv[1]]);", broadcaster)
assert "Аналитика" in http("/panel/analytics?period=quarter")
post("/panel/action", http("/panel/settings?tab=security"), action="logout")
assert "Войти через Twitch" in http("/panel")

member = str(int(broadcaster) + 1000000000)
fixture_session(member, "member_" + suffix)
db_php("$owner=row('SELECT c.id FROM channels c JOIN twitch_accounts t ON c.owner_id=t.user_id WHERE t.twitch_id=?',[$argv[1]]); $member=row('SELECT user_id FROM twitch_accounts WHERE twitch_id=?',[$argv[2]]); sql('INSERT INTO channel_members VALUES (?,?,?)',[$owner['id'],$member['user_id'],j(['moderation'])]);", broadcaster, member)
team = http("/panel/team")
target = re.search(r'name="channel" value="(\d+)"', team).group(1)
assert "Чат трансляции" in post("/panel/action", team, action="channel-switch", channel=target)
assert "Режимы автомодерации" in http("/panel/moderation")
assert "не предоставил доступ" in http("/panel/settings", accepted=(422,))
assert "не предоставил доступ" in http("/panel/analytics", accepted=(422,))
print("PASS: routing, Twitch OAuth redirect, callback state, Twitch identity fixtures, CSRF, disabled local auth, signed EventSub, acknowledged send, dedup, 7TV rendering, chat deletion, OBS link revocation, audio queue, Pro analytics, channel permissions")
