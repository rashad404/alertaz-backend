<?php
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Request;
use App\Http\Controllers\Api\AuthController;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!$app->environment('local','testing'))exit(1);
config(['database.connections.fixture'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''],
    'services.wallet'=>['api_url'=>'https://identity.invalid/api','client_id'=>'test-client','client_secret'=>'fixture'],
    'services.quicksms'=>['login'=>'dummy','password'=>'dummy','base_url'=>'https://sms.invalid'],
    'logging.default'=>'null']);
DB::setDefaultConnection('fixture');
DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, wallet_id INTEGER UNIQUE, name TEXT, email TEXT, phone TEXT, avatar TEXT, wallet_access_token TEXT, wallet_refresh_token TEXT, wallet_token_expires_at TEXT, provider TEXT, provider_id TEXT, email_verified_at TEXT, phone_verified_at TEXT, locale TEXT, timezone TEXT, created_at TEXT, updated_at TEXT)');
DB::statement('CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY,tokenable_type TEXT,tokenable_id INTEGER,name TEXT,token TEXT,abilities TEXT,expires_at TEXT,created_at TEXT,updated_at TEXT)');
Http::preventStrayRequests();
$urls=[];
Http::fake(function($request)use(&$urls){
    $urls[]=$request->url();
    if($request->url()==='https://identity.invalid/api/oauth/token'&&$request['client_id']==='test-client')
        return Http::response(['access_token'=>'fake','expires_in'=>3600]);
    if($request->url()==='https://identity.invalid/api/oauth/user')
        return Http::response(['data'=>['id'=>300,'name'=>'Example','email'=>'demo@example.invalid','verification'=>['email_verified'=>true]]]);
    return Http::response([],400);
});
$controller=app(AuthController::class);
$req=Request::create('/api/auth/wallet/callback','POST',['code'=>'fixture','code_verifier'=>'test-only','redirect_uri'=>'https://alert.az/auth/wallet/callback']);
for($i=0;$i<2;$i++){
    $response=$controller->walletCallback($req);
    if($response->getStatusCode()!==200||empty($response->getData(true)['data']['token']))throw new RuntimeException('Configured token exchange failed');
}
if(DB::table('users')->count()!==1||count($urls)!==4)throw new RuntimeException('Identity mismatch');
config(['services.wallet.api_url'=>'']);
if($controller->walletCallback($req)->getStatusCode()!==503||count($urls)!==4)throw new RuntimeException('Missing config reached network');
echo "Configured first and returning login, missing settings and identity count passed\n";
