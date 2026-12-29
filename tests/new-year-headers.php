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

// Exercise the real Laravel transport with an in-memory AWS handler only.
$config = (require dirname(__DIR__).'/config/mail.php')['mailers']['sayt-marketing'];
if ($config['transport'] !== 'ses-v2') throw new RuntimeException('Expected SES v2');
$mock = new Aws\MockHandler();
$mock->append(new Aws\Result(['MessageId' => 'local-fixture']));
$client = new Aws\SesV2\SesV2Client([
    'version' => 'latest', 'region' => 'us-east-2', 'credentials' => false, 'handler' => $mock,
]);
$transport = new Illuminate\Mail\Transport\SesV2Transport($client, $config['options']);
$email->from('sales@mail.sayt.az')->replyTo('sales@sayt.az')->to('test@example.invalid')->subject('Fixture')->text('Test');
$transport->send($email);
$command = $mock->getLastCommand();
if ($command['TenantName'] !== 'sayt-marketing' || $command['ConfigurationSetName'] !== 'sayt-marketing'
    || !str_contains((string)$command['Content']['Raw']['Data'], 'List-Unsubscribe-Post: List-Unsubscribe=One-Click')) {
    throw new RuntimeException('Invalid SES marketing request');
}
echo "Verified isolated SES v2 request with mock handler.\n";
