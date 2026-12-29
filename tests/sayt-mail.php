<?php
// No network or delivery. The same owner has two active clients.
use App\Models\UserEmailSender as Sender;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
require dirname(__DIR__).'/vendor/autoload.php';
$app=new Application(dirname(__DIR__));
$app->instance('config',new Repository(['services'=>['sayt_mail_client_id'=>41]]));
$db=new Manager($app);
$db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$db->bootEloquent();
$table=$db->getConnection();
$table->statement('CREATE TABLE user_email_senders (user_id INTEGER,email TEXT,name TEXT,is_verified INTEGER,is_active INTEGER,is_default INTEGER)');
function checkSender(bool $pass,string $why): void {if(!$pass)throw new RuntimeException($why);}
$marketing = 'sales@mail.sayt.az';
$sales = 'sales@sayt.az';
$url = 'https://sayt.az/2027/unsubscribe?key='.str_repeat('x', 40);
checkSender(Sender::validSaytRoute($marketing,$sales,$url,null),'Campaign replies go to sales');
checkSender(!Sender::validSaytRoute($marketing,$sales,null,null),'Unsubscribe required');
checkSender(!Sender::validSaytRoute($marketing,$marketing,$url,null),'No reply to outbound identity');
checkSender(!Sender::validSaytRoute($marketing,$sales,$url,'thread'),'No marketing thread replies');
checkSender(!Sender::validSaytRoute($sales,$sales,$url,null),'No campaign fallback to sales');
checkSender(Sender::validSaytRoute($sales,$sales,null,'thread'),'Sales replies unchanged');
foreach(['support@sayt.az','sales@sayt.az',$marketing] as $email){
    $table->table('user_email_senders')->insert(['email'=>$email,'user_id'=>7,'is_verified'=>1,'is_active'=>1,'is_default'=>0,'name'=>'Sayt.az']);
    checkSender(!Sender::isAllowedForUser(7,$email,42),'Sibling client must not share authorization');
    checkSender(!Sender::isAllowedForUser(7,$email),'No implicit default client');
    checkSender(!Sender::isAllowedForUser(8,$email,41),'Owner must match');
    checkSender(Sender::isAllowedForUser(7,$email,41),'Configured client accepted');
    checkSender(!Sender::getByEmail($email),'No campaign lookup');
    checkSender(!in_array($email,array_column(Sender::getAvailableSenders(7),'email'),true),'No shared campaign selection');
    $table->table('user_email_senders')->where('email',$email)->update(['is_verified'=>0]);
    checkSender(!Sender::isAllowedForUser(7,$email,41),'Verification required');
}
checkSender(Sender::isAllowedForUser(7,Sender::DEFAULT_EMAIL,42),'Default remains available');
echo "Sender isolation and verification passed\n";
