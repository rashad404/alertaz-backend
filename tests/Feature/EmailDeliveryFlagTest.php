<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\EmailDelivery;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EmailDeliveryFlagTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'flags', 'database.connections.flags'=>['driver'=>'sqlite','database'=>':memory:']]);
        (require database_path('migrations/2026_12_29_235900_create_email_delivery_flags.php'))->up();
    }

    public function test_screening_flags_only_suppress_marketing(): void
    {
        $address = 'screen@domain.example';
        foreach (EmailDelivery::MARKETING_HOLDS as $reason) {
            EmailDelivery::replace(['version'=>1, 'issued'=>time(), 'count'=>1, 'rows'=>[
                ['address_hash'=>EmailDelivery::key($address), 'reason'=>$reason, 'reported_at'=>time()],
            ]]);
            $this->assertTrue(EmailDelivery::blocked($address, true));
            $this->assertFalse(EmailDelivery::blocked($address));
            $this->assertFalse(EmailDelivery::blocked('corrected@domain.example', true));
        }
    }

    public function test_address_change_and_suppression(): void
    {
        $email = 'old@domain.example';
        $rows = [];
        foreach ([$email=>'invalid_mailbox', 'other@domain.example'=>'bounce', 'marketing@domain.example'=>'complaint'] as $address=>$reason) {
            $rows[] = ['address_hash'=>EmailDelivery::key($address), 'reason'=>$reason, 'reported_at'=>time()];
        }
        $snapshot = ['version'=>1, 'issued'=>time(), 'count'=>3, 'rows'=>$rows];
        EmailDelivery::replace($snapshot);
        EmailDelivery::replace($snapshot);
        $user = new User();
        $user->email = $email;
        $this->assertSame('invalid_mailbox', $user->email_delivery_flag);
        $this->assertSame($email, $user->email);
        $this->assertTrue(EmailDelivery::blocked(' OLD@domain.example '));
        $this->assertTrue(EmailDelivery::blocked('other@domain.example'));
        $this->assertFalse(EmailDelivery::blocked('marketing@domain.example'));
        $this->assertTrue(EmailDelivery::blocked('marketing@domain.example', true));
        $message = (new \Symfony\Component\Mime\Email())->to('new@domain.example')->bcc($email);
        $this->assertFalse(app('events')->until(new MessageSending($message)));
        $result = app(\App\Services\EmailService::class)->send($user, $email, 'Subject', 'Text');
        $this->assertSame('email_suppressed', $result['error_code']);
        $user->email = 'new@domain.example';
        $this->assertNull($user->email_delivery_flag);
        try {
            EmailDelivery::replace(array_replace($snapshot, ['count'=>4]));
            $this->fail('Incomplete snapshot accepted');
        } catch (\UnexpectedValueException $e) {
            $this->assertTrue(EmailDelivery::blocked($email));
        }
        EmailDelivery::replace(array_replace($snapshot, ['count'=>0, 'rows'=>[]]));
        $this->assertFalse(EmailDelivery::blocked($email));
    }

    public static function legacyCases(): array
    {
        return [[1], [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyCases')]
    public function test_paginated_ses_bounces_reconcile_legacy_mail_without_guessing(int $copies): void
    {
        DB::statement('create table messages(id integer primary key,channel text,recipient text,sender text,subject text,status text,is_test integer,provider_message_id text,sent_at text,error_message text)');
        $now = new \DateTimeImmutable();
        $email = 'old@domain.example';
        $sender = 'sender@domain.example';
        for ($i=0; $i<$copies; $i++) {
            DB::table('messages')->insert(['channel'=>'email','recipient'=>$email,'sender'=>'Team','subject'=>'Test',
                'status'=>'sent','is_test'=>0,'sent_at'=>$now->format('Y-m-d H:i:s')]);
        }
        $mock = new \Aws\MockHandler();
        $mock->append(new \Aws\Result(['SuppressedDestinationSummaries'=>[
            ['EmailAddress'=>$email,'Reason'=>'BOUNCE','LastUpdateTime'=>$now]],'NextToken'=>'next']));
        $mock->append(new \Aws\Result(['SuppressedDestination'=>['Attributes'=>['MessageId'=>'provider-id']]]));
        $mock->append(new \Aws\Result(['Subject'=>'Test','FromEmailAddress'=>"Team <$sender>",'Insights'=>[
            ['Destination'=>$email,'Events'=>[['Timestamp'=>$now,'Type'=>'SEND'],
                ['Type'=>'BOUNCE','Details'=>['Bounce'=>['BounceType'=>'PERMANENT','DiagnosticCode'=>'550-5.1.1 missing']]]]]]]));
        $mock->append(new \Aws\Result(['SuppressedDestinationSummaries'=>[
            ['EmailAddress'=>'marketing@domain.example','Reason'=>'COMPLAINT','LastUpdateTime'=>$now]]]));
        $ses = new \Aws\SesV2\SesV2Client(['region'=>'us-east-1','version'=>'latest','credentials'=>false,'handler'=>$mock]);
        $sync = new \App\Services\SesEmailFlags();
        $screen = ['version'=>1,'scanned'=>10,'issued'=>time(),'flags'=>[
            EmailDelivery::key($email)=>'suspect_typo',
            EmailDelivery::key('marketing@domain.example')=>'suspect_sample',
            EmailDelivery::key('pending@domain.example')=>'dns_pending',
        ]];
        $snapshot = $sync->sync($ses, $screen);
        $this->assertSame(3, $snapshot['count']);
        $this->assertSame('invalid_mailbox', EmailDelivery::reason($email));
        $this->assertSame('complaint', EmailDelivery::reason('marketing@domain.example'));
        $this->assertSame($copies===1 ? 1 : 0, DB::table('messages')->where('status','bounced')->count());
        $this->assertSame($copies===1 ? 'provider-id' : null, DB::table('messages')->value('provider_message_id'));
        $mock->append(new \Aws\Result(['SuppressedDestinationSummaries'=>[]]));
        $sync->sync($ses);
        $this->assertSame('dns_pending', EmailDelivery::reason('pending@domain.example'));
        $mock->append(new \Aws\Result(['SuppressedDestinationSummaries'=>[]]));
        $screen['flags'] = [];
        $sync->sync($ses, $screen);
        $this->assertNull(EmailDelivery::reason('pending@domain.example'));
    }
}
