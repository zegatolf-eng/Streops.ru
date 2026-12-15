<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/panel.php';

function checkArtist(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$img='https://is1-ssl.mzstatic.com/image/thumb/Music/v4/abc/100x100bb.jpg';
$song=['artistName'=>'Кино','name'=>'Звезда по имени Солнце','artworkUrl100'=>$img];
$chart=parseArtists('us',['feed'=>['updated'=>gmdate('r'),'results'=>[
    $song,['artistName'=>'кино']+$song,['artistName'=>'Music','artworkUrl100'=>'https://invalid.local/cover']+$song,
]]]);
checkArtist(count($chart['items'])===2 && $chart['items'][1]['rank']===3,'De-duplicate without changing chart rank');
checkArtist($chart['items'][1]['cover']==='' && str_ends_with($chart['items'][0]['cover'],'300x300bb.jpg'),'Only Apple artwork');
$chart=parseArtists('ru',['feed'=>['updated'=>['label'=>gmdate('c')],'entry'=>[[
    'im:name'=>['label'=>'Track'],'im:artist'=>['label'=>'Artist'],'im:image'=>[['label'=>$img]],
]]]]);
checkArtist($chart['items'][0]['track']==='Track','iTunes chart');
checkArtist(parseArtists('ru',[])===[] && parseArtists('us',['feed'=>['results'=>[]]])===[],'Invalid feeds');
foreach (artistCharts() as $data) checkArtist(count($data['items'])>=5,'Fallback catalog');
$profile=mixInput(['artists'=>['Кино'],'genres'=>['rock']]);
$content=j(['artists'=>['кино','Земфира','ЗЕМФИРА','<b>Нельзя</b>',123,'https://example.org','C418']]);
$names=mixAiParse(['choices'=>[['message'=>['content'=>$content]]]],$profile);
checkArtist($names===['Земфира','C418'],'Validate suggestions');
try { mixAiParse([],$profile); throw new RuntimeException('Invalid answer accepted'); } catch (UserError) {}
$profile['similar']=$names;
checkArtist(in_array('Земфира',mixTopics($profile,[]),true),'Artist is searchable');
$weights=mixWeights([['url'=>'a','title'=>'Кино — Song'],['url'=>'b','title'=>'Земфира — Song'],['url'=>'c','title'=>'Someone — Song']],$profile,[],[],[],[],time());
checkArtist($weights['a']['weight']>$weights['b']['weight'] && $weights['b']['weight']>$weights['c']['weight'],'Explicit preference before similar artist before other tracks');
$score=fn($seconds)=>mixAffinity([['url'=>'a','title'=>'Band — Track','status'=>'skipped','listened'=>$seconds]],[])['Band']??0;
checkArtist($score(5)<$score(30) && $score(30)<$score(120) && $score(-1)===0 && $score(0)===0,'Skip timing, failed track and blocked player');
echo "Artist catalogs, AI responses, ranking and skips OK\n";

// Exercise both request formats locally, without network access or real credentials.
function twitchHttp(string $url,string $method,array $headers,?string $payload): array {
    $request=data($payload);
    checkArtist($method==='POST','Request method');
    $content=j(['artists'=>['Artist A','Artist B']]);
    if ($url==='https://llm.api.cloud.yandex.net/foundationModels/v1/completion') {
        checkArtist($headers[0]==='Authorization: Api-Key test' && $request['modelUri']==='gpt://folder/yandexgpt-lite/latest','Yandex Cloud settings');
        checkArtist($request['jsonObject']===true && !$request['completionOptions']['stream'],'Non-streaming JSON response');
        $criteria=data($request['messages'][1]['text']);
        $body=['result'=>['alternatives'=>[['message'=>['text'=>$content]]]]];
    } elseif ($url==='https://octavapi.shop/v1/chat/completions') {
        $providerFields=['artists','genres','discovery','exclude'];
        checkArtist($headers[0]==='Authorization: Bearer test' && $request['model']==='gpt-6-luna','OctavAPI credentials');
        checkArtist($request['max_tokens']===900 && !isset($request['thinking']) && !$request['stream'],'Economy');
        $criteria=data($request['messages'][1]['content']);
        $body=['choices'=>[['message'=>['content'=>$content]]]];
    } else {
        checkArtist($url==='https://api.openai.com/v1/chat/completions' && $headers[0]==='Authorization: Bearer test','OpenAI settings');
        checkArtist(!$request['store'] && $request['response_format']['type']==='json_schema','Structured output');
        $criteria=data($request['messages'][1]['content']);
        $body=['choices'=>[['message'=>['content'=>$content]]]];
    }
    checkArtist(array_keys($criteria)===($providerFields??['artists','genres','discovery']),'Only send declared preferences');
    return [200,$body];
}
$config['APP_KEY']=base64_encode(random_bytes(32));
foreach (array_keys(MIX_AI_PROVIDERS) as $provider) {
    [$status,$body]=mixAiCall($profile,['provider'=>$provider,'folder'=>'folder','secret'=>seal('test')]);
    checkArtist($status===200 && mixAiParse($body,$profile)===['Artist A','Artist B'],'Provider response');
}
echo "AI provider contracts OK\n";
$recent=['artists'=>['Дора'],'exclude'=>['Моргенштерн','Кино'],'resting'=>array_fill_keys(mixArtistKeys('Баста'),true)];
$reply=j(['artists'=>['DORA','MORGENSHTERN','Кино','Баста','Монеточка','монеточка','Земфира']]);
checkArtist(mixAiParse(['choices'=>[['message'=>['content'=>$reply]]]],$recent)===['Монеточка','Земфира'],'AI excludes prior names and aliases');
$payload=mixDiscoveryInput(['artists'=>array_fill(0,20,str_repeat('Я',64)),'genres'=>array_keys(MIX_GENRES),'discovery'=>'balanced'],array_fill(0,24,str_repeat('Я',64)));
checkArtist(strlen($payload)>3200 && count(data($payload)['artists'])===20 && count(data($payload)['exclude'])===24,'full UTF-8 input');
echo "Discovery diversity and request budget OK\n";
$config['OCTAVAPI_KEY']='test';
$shared=['shared'=>true,'secret'=>hash('sha256','test'),'provider'=>'octav'];
[$status,$body]=mixAiCall($profile,$shared);
checkArtist($status===200 && mixAiParse($body,$profile)===['Artist A','Artist B'],'shared OctavAPI request');
$config['OCTAVAPI_KEY']='rotated';
try {mixAiCall($profile,$shared);throw new RuntimeException('stale credential sent');} catch(UserError) {}
checkArtist(artistNames('Шут и Король')[0]==='Король и Шут','artist name in reversed order');
checkArtist(artistNames('шут король')[0]==='Король и Шут','omitted conjunction');
checkArtist(artistNames('Шут')[0]==='Шут','partial name not force-matched');
$lunaSongs=[];
$lunaReply=j(['artists'=>[['name'=>'Кино','song'=>'Группа крови'],['name'=>'Дора','song'=>'https://invalid.local']]]);
$lunaNames=mixAiParse(['choices'=>[['message'=>['content'=>$lunaReply]]]],['artists'=>[]],$lunaSummary,$lunaSongs);
checkArtist($lunaNames===['Кино','Дора'] && $lunaSongs===['Кино'=>'Группа крови'],'Luna song hints use plain titles only');
