<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
if (PHP_SAPI!=='cli') exit(1);
if ($argc!==4 || !in_array($argv[2],['start','plus','pro'],true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$argv[3])) {
    fwrite(STDERR,"Usage: php bin/entitlement.php twitch_login plus 2027-01-31\n");
    exit(2);
}
[, $account,$plan,$date]=$argv;
$expiry=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
if (!$expiry || $expiry->format('Y-m-d')!==$date || $expiry->getTimestamp()<=time()) {
    fwrite(STDERR,"Choose a future expiration date in UTC.\n"); exit(2);
}
$owner=str_contains($account,'@') && !str_starts_with($account,'@')
    ? row('SELECT id FROM users WHERE email=? AND verified_at IS NOT NULL',[strtolower($account)])
    : row('SELECT user_id id FROM twitch_accounts WHERE login=?',[strtolower(ltrim($account,'@'))]);
if (!$owner) { fwrite(STDERR,"Owner not found.\n"); exit(3); }
$channel=channel((int)$owner['id']);
atomic(function() use($channel,$plan,$expiry) {
    sql('INSERT INTO channel_access(channel_id,plan,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE plan=VALUES(plan),expires_at=VALUES(expires_at)',[
        $channel['id'],$plan,$expiry->format('Y-m-d H:i:s'),
    ]);
    sql('INSERT INTO access_audit(channel_id,kind,data) VALUES (?,?,?)',[$channel['id'],'plan_cli',j(['plan'=>$plan,'expiry'=>$expiry->format(DATE_ATOM)])]);
});
echo "Entitlement saved.\n";
