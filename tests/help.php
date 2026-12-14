<?php
declare(strict_types=1);
require __DIR__.'/../app/help.php';
function h(mixed $s): string {return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
$index=helpIndex();
foreach (DOCS as $key=>[$title,$summary,$steps,$target]) {
    if (!str_contains($index,'href="/docs/'.$key.'"') || count($steps)<3 ||
        !str_contains(helpGuide($key,true),'href="'.$target.'"') ||
        !str_contains(helpGuide($key,false),'href="/login"')) throw new RuntimeException($key);
}
echo count(DOCS)." guides OK\n";
