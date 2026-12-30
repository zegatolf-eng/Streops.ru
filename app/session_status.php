<?php
declare(strict_types=1);
// Keep the session registry in private storage; never expose PHP cookie IDs.
function sessionMarker(string $sid): ?string {
    if (!preg_match('/^[a-f0-9]{64}$/D',$sid)) return null;
    return ROOT.'/var/session-meta/'.$sid.'.json';
}
function sessionDevice(string $ua): string {
    $os=match(true){str_contains($ua,'Android')=>'Android',str_contains($ua,'iPhone')||str_contains($ua,'iPad')=>'iOS',str_contains($ua,'Windows')=>'Windows',str_contains($ua,'Macintosh')=>'macOS',str_contains($ua,'Linux')=>'Linux',default=>'Устройство'};
    $browser=match(true){str_contains($ua,'Edg/')=>'Edge',str_contains($ua,'OPR/')=>'Opera',str_contains($ua,'Firefox/')=>'Firefox',str_contains($ua,'Chrome/')=>'Chrome',str_contains($ua,'Safari/')=>'Safari',default=>'Браузер'};
    return $browser.' · '.$os;
}
function sessionInfo(string $sid,int $uid): ?array {
    $marker=sessionMarker($sid);
    if (!$marker || !is_file($marker) || is_link($marker)) return null;
    try {
        $record=data(file_get_contents($marker)?:null);
        if (($record['uid']??0)!==$uid) return null;
        $id=unseal((string)($record['ref']??''));
        if (!preg_match('/^[A-Za-z0-9,-]{16,128}$/D',$id)) return null;
        $path=ROOT.'/var/php-sessions/sess_'.$id;
        if (!is_file($path) || is_link($path)) return null;
        return ['device'=>(string)($record['device']??'Браузер')];
    } catch (Throwable) {return null;}
}
function rememberSession(int $uid): void {
    $sid=(string)($_SESSION['sid']??'');$marker=sessionMarker($sid);
    $id=session_id();
    if (!$marker || !preg_match('/^[A-Za-z0-9,-]{16,128}$/D',$id)) return;
    if (sessionInfo($sid,$uid)) return;
    $dir=dirname($marker);
    if ((!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir))||is_link($dir)||!is_writable($dir)) return;
    try {
        $temp=tempnam($dir,'meta-');
        if (!$temp) return;
        $record=j(['uid'=>$uid,'ref'=>seal($id),'device'=>sessionDevice((string)($_SERVER['HTTP_USER_AGENT']??''))]);
        if (file_put_contents($temp,$record,LOCK_EX)!==false) {chmod($temp,0600);rename($temp,$marker);}
        if (is_file($temp)) @unlink($temp);
    } catch (Throwable) {error_log('STREOPS session metadata unavailable');}
}
function forgetSession(string $sid): void {
    $marker=sessionMarker($sid);
    if ($marker && is_file($marker) && !is_link($marker)) @unlink($marker);
}
function retireCurrentSession(): void {
    $sid=(string)($_SESSION['sid']??'');$uid=(int)($_SESSION['uid']??0);
    if (!$uid || !sessionMarker($sid)) return;
    sql('DELETE FROM sessions WHERE user_id=? AND id=?',[$uid,$sid]);
    forgetSession($sid);
}
