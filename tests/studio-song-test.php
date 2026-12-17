<?php
declare(strict_types=1);
// Fixture-only order processing; no Twitch, network or real database.
class UserError extends RuntimeException {}
function pref(array $ch,string $key): array { return ['duplicates'=>true]; }
function j(array $value): string { return json_encode($value,JSON_THROW_ON_ERROR); }
function data(string $value): array { return json_decode($value,true,512,JSON_THROW_ON_ERROR); }
function row(string $query,array $params=[]): ?array {
    global $duplicate;
    if (str_contains($query,'COUNT(*)')) return ['c'=>0];
    if (str_contains($query,'COALESCE(MAX')) return ['next'=>1];
    if (str_contains($query,'FOR UPDATE')) return ['id'=>5];
    if (str_contains($query,'url=?') && $duplicate) return ['id'=>10];
    return null;
}
function reviewVideoOrders(array $ch): void {}
function sql(string $query,array $params=[]): void {
    global $writes,$failEvent;
    if (str_contains($query,'INSERT INTO events') && $failEvent) throw new RuntimeException('Fixture event write failure');
    $writes[]=[$query,$params];
}
function atomic(callable $callback): void {
    global $writes;
    $before=$writes;
    try {$callback();} catch (Throwable $e) {$writes=$before;throw $e;}
}
require __DIR__.'/../app/jobs.php';
$job=['id'=>42,'actor_id'=>'456','data'=>j(['actor'=>'Viewer','source'=>'chat'])];
$ch=['id'=>5];
$track=['https://example.invalid/song','video','Track <title>'];
$writes=[];$duplicate=false;$failEvent=false;
finishSong($ch,$job,$track);
if (count($writes)!==4 || !str_contains($writes[0][0],'INSERT INTO tracks') || $writes[2][1]!==[5,'local.song','job:42','456','Viewer',j(['title'=>'Track <title>','source'=>'chat'])] || !str_contains($writes[3][0],"status='done'")) throw new RuntimeException('Accepted order event inconsistent');
echo "PASS accepted order is recorded exactly once with actual source and title\n";
$writes=[];$duplicate=true;
try {finishSong($ch,$job,$track);throw new LogicException('Expected duplicate rejection');} catch (UserError) {}
if ($writes) throw new RuntimeException('Rejected order created an event');
echo "PASS rejected order creates no event\n";
$writes=[];$duplicate=false;$failEvent=true;
try {finishSong($ch,$job,$track);throw new LogicException('Expected event failure');} catch (RuntimeException) {}
if ($writes) throw new RuntimeException('Order transaction was not rolled back');
echo "PASS queue and event are atomic\n";
