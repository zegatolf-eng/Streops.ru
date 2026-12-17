<?php
declare(strict_types=1);
// Isolated worker regression test. No database, credentials, network or Twitch actions.
class UserError extends RuntimeException {}
final class Result {
    public function __construct(private array $rows=[],private int $affected=0) {}
    public function fetchAll(): array { return $this->rows; }
    public function rowCount(): int { return $this->affected; }
}
function sql(string $query,array $params=[]): Result {
    global $job,$status,$stale;
    if (str_starts_with($query,'SELECT * FROM provider_jobs')) return new Result($status==='pending'?[$job]:[]);
    if (str_contains($query,"status='expired'")) {
        if ($stale && $status==='pending') { $status='expired'; return new Result([],1); }
        return new Result();
    }
    if (str_contains($query,"SET status='failed'")) {
        if (str_contains($query,"AND status='dispatching'") && $status!=='dispatching') return new Result();
        $status='failed'; return new Result([],1);
    }
    if (str_contains($query,"SET status='done'")) { $status='done'; return new Result([],1); }
    if (str_contains($query,'SET status=?,attempts=?')) {
        if ($status!=='pending') return new Result();
        $status=$params[0]; return new Result([],1);
    }
    throw new LogicException('Unexpected test query');
}
function row(string $query,array $params=[]): ?array { return ['id'=>1,'owner_id'=>2]; }
function data(?string $text): array { return json_decode($text??'{}',true,512,JSON_THROW_ON_ERROR); }
function future(int $seconds): string { return gmdate('Y-m-d H:i:s',time()+$seconds); }
function atomic(callable $callback): mixed { return $callback(); }
function notice(int $uid,string $title,string $body): void { $GLOBALS['notices']++; }
function applyRuleJob(array $channel,array $job,array $payload): void {
    global $scenario,$status,$calls;
    if ($scenario==='before') throw new RuntimeException('Before dispatch');
    $status='dispatching'; $calls++;
    if ($scenario==='after') throw new RuntimeException('Outcome unknown');
}
require __DIR__.'/../app/jobs.php';
function run(string $case,bool $old,string $expected,int $dispatches,int $expectedNotices): void {
    global $scenario,$status,$stale,$calls,$job,$notices;
    $scenario=$case; $status='pending'; $stale=$old; $calls=0; $notices=0;
    $job=['id'=>1,'channel_id'=>1,'kind'=>'rule','data'=>'{}','attempts'=>0];
    workProviderJobs(microtime(true)+60);
    if ($status!==$expected || $calls!==$dispatches || $notices!==$expectedNotices) throw new RuntimeException('Failed: '.$case);
    echo 'PASS '.$case.PHP_EOL;
}
run('fresh',false,'done',1,0);
run('stale',true,'expired',0,0);
run('before',false,'pending',0,0);
run('after',false,'failed',1,1);
