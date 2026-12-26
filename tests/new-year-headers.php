<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\Services\EmailService;
$url='https://sayt.az/2027/unsubscribe?key='.str_repeat('b',400);
$email=new Symfony\Component\Mime\Email();
foreach(EmailService::listHeaders($url) as $key=>$value)$email->getHeaders()->addTextHeader($key,$value);
$raw=$email->getHeaders()->toString();
if(!str_contains($raw,'List-Unsubscribe-Post: List-Unsubscribe=One-Click')||
   !str_contains($raw,'<'.$url.'>'))throw new RuntimeException('Invalid serialized headers');
foreach(['https://other.test/2027/unsubscribe?key=abc',$url."\r\nBcc: test@example.invalid"] as $bad){
    try{EmailService::listHeaders($bad);throw new RuntimeException('Bad link allowed');}catch(InvalidArgumentException){}
}
echo "Verified both serialized unsubscribe headers and invalid URLs. No delivery.\n";
