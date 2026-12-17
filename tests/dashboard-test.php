<?php
declare(strict_types=1);

// php tests/dashboard-test.php — isolated views, no bootstrap, database or network.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../app/access.php';
require_once __DIR__.'/../app/views_v1.php';
require_once __DIR__.'/../app/screens.php';

function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function j(mixed $v): string { return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); }
function data(?string $v): array { return $v ? (json_decode($v,true) ?: []) : []; }
function csrf(): string { return hidden('csrf','fixture'); }
function opsBanner(): string { return ''; }
function noticeFlash(): string { return ''; }
function emoteCatalog(array $ch): array { return ['global'=>[],'channel'=>[]]; }
function visibleChat(array $ch): array { return []; }
function emotePicker(array $catalog): string { return '<details></details>'; }
function twitchReady(): bool { return true; }
function twitchLoginReady(): bool { return true; }
function displayTime(string $value,string $zone): string { return $value; }
function coverTag(array $ch,array $song): string { return '<span class="track-art"></span>'; }
function musicOutput(array $ch): array { return ['mode'=>$ch['output']??'browser']; }
function pref(array $ch,string $key): array { return $ch[$key]??[]; }
if (!function_exists('mb_substr')) {
    // ASCII-only fixture name for minimal CLI installations.
    function mb_substr(string $s,int $start,int $length): string { return substr($s,$start,$length); }
    function mb_strtoupper(string $s): string { return strtoupper($s); }
}
function row(string $query,array $args): ?array {
    global $playing,$queue;
    return match(true) {
        str_contains($query,'FROM subscriptions')=>['status'=>'enabled'],
        str_contains($query,'FROM notices')=>['c'=>0],
        str_contains($query,"status='queued'")=>['c'=>count($queue)],
        str_contains($query,"status='playing'")=>$playing,
        default=>throw new RuntimeException($query),
    };
}
function sql(string $query,array $args): array|object {
    global $queue,$events;
    if (str_contains($query,'FROM tracks')) return $queue;
    if (!str_contains($query,'FROM notices')&&!str_contains($query,'FROM events')) throw new RuntimeException($query);
    return new class(str_contains($query,'FROM notices')?[]:$events) {
        public function __construct(private array $rows) {}
        public function fetchAll(): array { return $this->rows; }
    };
}
function checkMarkup(string $html,array $required,array $absent=[]): void {
    foreach ($required as $text) if (!str_contains($html,$text)) throw new RuntimeException('Missing '.$text);
    foreach ($absent as $text) if (str_contains($html,$text)) throw new RuntimeException('Unexpected '.$text);
}
function dashboard(): string {
    global $u,$ch;
    [$main,$aside]=homeScreen($u,$ch);
    ob_start();
    shell($u,'/panel','Главная',$main,$aside);
    return ob_get_clean();
}

$queue=$events=[];
$playing=null;
$u=['name'=>'Test','id'=>5,'timezone'=>'UTC'];
$ch=['id'=>67,'twitch_id'=>null,'twitch_login'=>null,'stream_checked'=>null,'stream_json'=>null];
checkMarkup(dashboard(),['data-stream-state="unlinked"','Подключить Twitch','Событий пока нет.','В очереди пока нет треков.'],
    ['name="message"','id="chat-emote-picker"','data-stream-state="live"']);
$ch['twitch_id']='9';
$ch['twitch_login']='channel';
checkMarkup(streamInner($ch),['data-stream-state="waiting"','data-start=""']);
$ch['stream_checked']=gmdate('Y-m-d H:i:s');
checkMarkup(streamInner($ch),['data-stream-state="offline"','<dd>—</dd>']);
$ch['stream_json']=j(['title'=>'Live <title> & music','viewer_count'=>0,'started_at'=>'2025-01-02T03:04:05Z']);
$ch['stream_checked']=gmdate('Y-m-d H:i:s',time()-300);
checkMarkup(streamInner($ch),['data-stream-state="stale"','<dd>—</dd>','data-start=""'],['Live','В эфире']);
$ch['stream_checked']=gmdate('Y-m-d H:i:s');
$playing=['id'=>9,'title'=>'Now <track>'];
$queue=[['title'=>'Next <track>','requester_id'=>'1','nickname'=>'<user>','video_id'=>'ok']];
$events=[['kind'=>'channel.ban','actor'=>'<actor>','created'=>'12:00','data'=>j(['reason'=>'<reason>'])]];
$page=dashboard();
if (in_array('--preview',$argv,true)) echo 'STUDIO_FIXTURE:'.base64_encode($page).PHP_EOL;
checkMarkup($page,[
    '/assets/dashboard.v1.css','dashboard-home has-aside','data-stream-state="live"','Live &lt;title&gt; &amp; music',
    '<dd>0</dd>','data-start="2025-01-02T03:04:05Z"','href="/panel/analytics"','href="/panel/events"',
    'href="/panel/settings?tab=integrations"','href="/panel/settings?tab=check"','data-channel="channel"',
    'href="/panel/settings"','href="/panel/notifications"',
    'href="#chat"','data-open-dialog="chat-preferences"','name="action" value="chat"','name="message"',
    'name="context" value="67"','name="csrf" value="fixture"','name="action" value="music-audio"',
    'data-hm="browser" data-id="9"','data-hm-play','data-hm-next','href="/panel/music#music-queue"',
    'Now &lt;track&gt;','Next &lt;track&gt;','&lt;user&gt;','&lt;actor&gt;','&lt;reason&gt;',
    'data-activity-filter=""','data-activity-filter="ban"','data-activity-filter="subscribe"','data-activity-filter="follow"','data-activity-filter="song"','data-activity-filter="reward"',
    'studio-system.v1.css','studio-nav.v1.js','studio-route-dialog','studio-search-open','@channel','<strong>Streops</strong>',
],['<track>','<actor>','<reason>']);
foreach (['chat','chat-lines','chat-delivery-status','chat-preferences','chat-emote-picker','stream-status','duration','activity','home-music'] as $id) {
    if (substr_count($page,' id="'.$id.'"')!==1) throw new RuntimeException('Expected exactly one #'.$id);
}
$ch['output']='obs';
$ch['music-widget-seen']=['song'=>9,'state'=>'playing'];
$ch['music-audio']=['volume'=>36];
checkMarkup(homeMusic($ch),['data-hm="obs"','aria-label="Пауза"','<output>36%</output>']);
$ch['output']='offline';
checkMarkup(homeMusic($ch),['Ожидание OBS','aria-label="Следующий трек" disabled']);
$events=[];
checkMarkup(recentActivity($u,$ch,'ban'),['Блокировок и тайм-аутов пока нет.']);
checkMarkup(recentActivity($u,$ch,'subscribe'),['Подписок пока нет.']);
checkMarkup(recentActivity($u,$ch,'follow'),['Новых фолловеров пока нет.']);
checkMarkup(recentActivity($u,$ch,'song'),['Музыкальных заказов пока нет.']);
checkMarkup(recentActivity($u,$ch,'reward'),['Использованных наград пока нет.']);
$ch['permissions']=j([]);
$ownerOnly=['id="home-music"','href="/panel/music"','href="/panel/settings"','href="/panel/notifications"','href="/panel/settings?tab=integrations"','href="/panel/settings?tab=check"'];
checkMarkup(dashboard(),['только для чтения','id="chat-lines"','href="/panel/team"','Сменить канал'],array_merge($ownerOnly,[
    'name="message"','id="chat-emote-picker"','href="/panel/analytics"','href="/panel/events"',
]));
$ch['permissions']=j(['chat','analytics']);
checkMarkup(dashboard(),['name="message"','id="chat-emote-picker"','href="/panel/analytics"','href="/panel/events"'],$ownerOnly);
ob_start();
shell($u,'/panel/analytics','Аналитика','');
$analytics=ob_get_clean();
checkMarkup($analytics,['studio-system.v1.css','studio-route-dialog','Сменить канал'],['href="/panel/settings"','href="/panel/music"','dashboard.v1.css']);
ob_start();
authView('/login');
$login=ob_get_clean();
checkMarkup($login,['public-site auth-page','Твой стрим. Твои правила.','href="/login/twitch"','studio-system.v1.css']);
ob_start();
htmlPage('Streops','','public-site');
checkMarkup(ob_get_clean(),['public-site'],['dashboard.v1.css','id="chat"']);
echo "Dashboard view tests passed.\n";
