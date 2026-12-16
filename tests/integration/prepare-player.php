<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('STREOPS_ENGINE_TEST')!=='yes') exit(1);
require dirname(__DIR__,2).'/app/bootstrap.php';
require ROOT.'/app/panel.php';
atomic(function(){
    row('SELECT id FROM channels WHERE id=1 FOR UPDATE');
    if (row("SELECT id FROM tracks WHERE channel_id=1 AND status IN ('playing','queued')")) throw new RuntimeException('Use an empty test channel');
    foreach (['BBBBBBBBBBB'=>'playing','AAAAAAAAAAA'=>'queued'] as $id=>$state) {
        ytVerdict($id,true,['duration'=>200]);
        sql('INSERT INTO tracks(channel_id,title,url,video_id,position,status) VALUES (1,?,?,?,?,?)',['Fixture — '.$id,'yt:'.$id,$id,998,$state]);
    }
    sql("UPDATE tracks SET requester_id='101' WHERE channel_id=1 AND status='queued'");
    sql("INSERT INTO events(channel_id,actor_id,actor,kind,data) VALUES (1,'101','Ника','channel.chat.message','{}')");
});
